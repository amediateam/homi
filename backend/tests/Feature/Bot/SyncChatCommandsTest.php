<?php

use App\Enums\Identity\BotChatState;
use App\Events\Identity\SettingsChanged;
use App\Jobs\Telegram\SyncChatCommands;
use App\Models\User;
use App\Services\Identity\SettingsService;
use App\Services\Telegram\BotCommandList;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-52, section 4: the chat's command menu is set by the queued job `SyncChatCommands` — one per user, on `telegram`,
 * never two runs of a user at once — so no update handler waits on `setMyCommands`. Each run reads the user, the
 * settings' locale and the chat state fresh; it does nothing for a chat that already shows the list or is not
 * `active`, else makes one call with no transaction open and records the two columns only where they still hold what
 * it read. A record that lost queues one forced run, which calls again. Cases that need a real queue use the database
 * connection and a worker that stops when the queue is empty; the sync queue would drop a released job.
 */

beforeEach(function (): void {
    Event::fake([SettingsChanged::class]);
    $this->api = FakeBotApi::install();
});

function menuUser(int $offset = 0, array $attributes = []): User
{
    return User::factory()->telegram()->create($attributes + ['telegram_user_id' => UpdateFactory::FIRST_USER_ID + $offset, 'bot_chat_state' => BotChatState::Active, 'language_code' => 'ru']);
}

/** @return list<array{locale: string|null, chat: mixed}> the menus set, as the locale whose list each carries */
function menusSet(FakeBotApi $api): array
{
    $byList = [];

    foreach (['ru', 'uz', 'en'] as $locale) {
        $byList[json_encode(app(BotCommandList::class)->for($locale))] = $locale;
    }

    return array_values(array_map(
        fn (array $call): array => ['locale' => $byList[json_encode($call[1]['commands'])] ?? null, 'chat' => $call[1]['scope']['chat_id'] ?? null],
        array_filter($api->calls(), fn (array $call): bool => $call[0] === 'setMyCommands'),
    ));
}

function onDatabaseQueue(): void
{
    config(['queue.default' => 'database']);
}

/** Works the database queue until it is empty; the memory bound is the test process's, not the worker default (128 MB). */
function workTelegramQueue(): void
{
    Artisan::call('queue:work', ['connection' => 'database', '--queue' => 'telegram', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);
}

function chooseLocale(User $user, string $locale): void
{
    app(SettingsService::class)->patch($user, ['locale' => $locale]);
}

it('runs on the telegram queue, unique per user until it starts, never overlapping, inside the supervisor timeout', function (): void {
    $job = new SyncChatCommands(42);
    $middleware = $job->middleware();

    expect($job->queue)->toBe('telegram')
        ->and($job)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)
        ->and($job->uniqueId())->toBe('42')
        ->and((new SyncChatCommands(43))->uniqueId())->toBe('43')
        ->and($middleware)->toHaveCount(1)
        ->and($middleware[0])->toBeInstanceOf(WithoutOverlapping::class)
        ->and($middleware[0]->key)->toBe('42')
        ->and($middleware[0]->expiresAfter)->toBeGreaterThan($job->timeout)
        ->and($job->timeout)->toBeGreaterThan(22)
        ->and($job->timeout)->toBeLessThan(config('horizon.defaults.supervisor-telegram.timeout'))
        ->and($job->tries)->toBeGreaterThan(1)->toBeLessThanOrEqual(10);
});

it('queues one run per user, and one user does not hold up another', function (): void {
    onDatabaseQueue();
    $first = menuUser();
    $second = menuUser(1);
    chooseLocale($first, 'uz');
    chooseLocale($second, 'en');

    app(BotCommandList::class)->syncChat($first);
    app(BotCommandList::class)->syncChat($first);
    app(BotCommandList::class)->syncChat($second);
    $queued = DB::table('jobs')->count();
    workTelegramQueue();

    expect($queued)->toBe(2)
        ->and(menusSet($this->api))->toEqualCanonicalizing([
            ['locale' => 'uz', 'chat' => UpdateFactory::FIRST_USER_ID],
            ['locale' => 'en', 'chat' => UpdateFactory::FIRST_USER_ID + 1],
        ]);
});

it('queues the next run for a switch made while a run calls, and that run sets the latest locale', function (): void {
    onDatabaseQueue();
    $user = menuUser();
    chooseLocale($user, 'uz');
    $switched = false;
    $this->api->during('setMyCommands', function () use (&$switched, $user): void {
        if (! $switched) {
            $switched = true;
            chooseLocale($user, 'en');
            app(BotCommandList::class)->syncChat($user);
        }
    });

    app(BotCommandList::class)->syncChat($user);
    workTelegramQueue();

    expect(array_column(menusSet($this->api), 'locale'))->toBe(['uz', 'en'])
        ->and($user->fresh()?->bot_commands_locale)->toBe('en')
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('makes no call when the columns already show the settings locale, or the chat is not active', function (array $attributes): void {
    $user = menuUser(0, $attributes);
    chooseLocale($user, 'uz');
    $user->forceFill(['bot_commands_locale' => $attributes['bot_commands_locale'] ?? null, 'bot_commands_version' => $attributes['bot_commands_version'] ?? null])->save();

    SyncChatCommands::dispatchSync($user->id);

    expect($this->api->calls())->toBe([]);
})->with([
    'columns match' => [fn (): array => ['bot_commands_locale' => 'uz', 'bot_commands_version' => app(BotCommandList::class)->version()]],
    'blocked' => [['bot_chat_state' => BotChatState::Blocked]],
    'never' => [['bot_chat_state' => BotChatState::Never]],
]);

it('waits while another run of the same user holds it, then runs', function (): void {
    onDatabaseQueue();
    $user = menuUser();
    chooseLocale($user, 'uz');
    $running = Cache::lock('laravel-queue-overlap:'.SyncChatCommands::class.':'.$user->id, 60);
    expect($running->get())->toBeTrue();

    app(BotCommandList::class)->syncChat($user);
    workTelegramQueue();
    $whileHeld = $this->api->calls();
    $running->release();
    $this->travel(10)->seconds();
    workTelegramQueue();

    expect($whileHeld)->toBe([])
        ->and(array_column(menusSet($this->api), 'locale'))->toBe(['uz']);
});

it('does not record over columns changed during its call, and queues a forced run that calls again', function (): void {
    onDatabaseQueue();
    $user = menuUser();
    chooseLocale($user, 'uz');
    $changed = false;
    $this->api->during('setMyCommands', function () use (&$changed, $user): void {
        if (! $changed) {
            $changed = true;
            User::query()->whereKey($user->id)->update(['bot_commands_locale' => 'uz', 'bot_commands_version' => app(BotCommandList::class)->version()]);
        }
    });

    app(BotCommandList::class)->syncChat($user);
    workTelegramQueue();

    expect(array_column(menusSet($this->api), 'locale'))->toBe(['uz', 'uz'])
        ->and($user->fresh()?->bot_commands_locale)->toBe('uz')
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('queues the forced run even while an ordinary run of the user is already queued', function (): void {
    onDatabaseQueue();
    $user = menuUser();
    chooseLocale($user, 'uz');
    $changed = false;
    $this->api->during('setMyCommands', function () use (&$changed, $user): void {
        if (! $changed) {
            $changed = true;
            User::query()->whereKey($user->id)->update(['bot_commands_locale' => 'uz', 'bot_commands_version' => app(BotCommandList::class)->version()]);
            app(BotCommandList::class)->syncChat($user);
        }
    });

    app(BotCommandList::class)->syncChat($user);
    workTelegramQueue();

    expect(array_column(menusSet($this->api), 'locale'))->toBe(['uz', 'uz']);
});

it('calls setMyCommands with no database transaction open', function (): void {
    $user = menuUser();
    chooseLocale($user, 'uz');
    $baseline = DB::transactionLevel();
    $levels = [];
    $this->api->during('setMyCommands', function () use (&$levels): void {
        $levels[] = DB::transactionLevel();
    });

    SyncChatCommands::dispatchSync($user->id);

    expect($levels)->toBe([$baseline]);
});
