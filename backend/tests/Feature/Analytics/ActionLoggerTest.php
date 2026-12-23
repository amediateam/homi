<?php

use App\Enums\Analytics\ActionChannel;
use App\Models\ActionLogEntry;
use App\Models\User;
use App\Services\Analytics\ActionLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ActionLogPartitions;

/*
 * WP-47: `ActionLogger`, the one writer of `user_action_log` — the catalogue's rules, the fingerprint of `app_error`,
 * the personal-data patterns, one INSERT for many events, and a refused write that leaves the caller's work alone.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Date::setTestNow(CarbonImmutable::now()->startOfSecond());
    $this->user = User::factory()->create();
    $this->logger = app(ActionLogger::class);
});

/**
 * The props with their keys sorted at every level: PostgreSQL's `jsonb` keeps keys in its own order, SQLite as written.
 *
 * @param  array<array-key, mixed>  $props
 * @return array<array-key, mixed>
 */
function sortedProps(array $props): array
{
    ksort($props);

    return array_map(fn (mixed $value): mixed => is_array($value) ? sortedProps($value) : $value, $props);
}

/** @return array<string, mixed> the props of the one row, keys sorted */
function loggedProps(): array
{
    return sortedProps(ActionLogEntry::query()->sole()->props);
}

it('stores nothing and answers false for a name outside the catalogue', function (string $name): void {
    expect($this->logger->record($this->user, ActionChannel::App, $name, ['listing_id' => 1]))->toBeFalse()
        ->and(ActionLogEntry::query()->count())->toBe(0);
})->with(['something_new', 'App_Launch', '', 'owner_unknown']);

it('keeps only the keys of the catalogue', function (): void {
    $this->logger->record($this->user, ActionChannel::App, 'original_opened', [
        'listing_id' => 71234, 'src' => 'button', 'whatever' => [1, 2, 3], 'text' => 'hello', 'error' => ['kind' => 'boot'],
    ]);

    expect(loggedProps())->toBe(sortedProps(['listing_id' => 71234, 'src' => 'button']));
});

it('drops an enum value outside its set', function (mixed $src): void {
    $this->logger->record($this->user, ActionChannel::App, 'original_opened', ['listing_id' => 7, 'src' => $src]);

    expect(loggedProps())->toBe(['listing_id' => 7]);
})->with(['elsewhere', 'BUTTON', 1, true, 'a list' => [['button']]]);

it('keeps filter launch intent and allows web attribution only on app_launch', function (string $name, string $source, array $expected): void {
    $this->logger->record($this->user, ActionChannel::App, $name, ['entry' => 'filter', 'source' => $source]);

    expect(loggedProps())->toBe($expected);
})->with([
    'web launch' => ['app_launch', 'web', ['entry' => 'filter', 'source' => 'web']],
    'unknown source' => ['app_launch', 'elsewhere', ['entry' => 'filter']],
    'opened' => ['app_opened', 'web', ['entry' => 'filter']],
]);

it('cuts a string over its cap to the cap, in characters', function (): void {
    $this->logger->record($this->user, ActionChannel::App, 'app_launch', ['v' => str_repeat('я', 50), 'platform' => 'android']);

    expect(loggedProps()['v'])->toBe(str_repeat('я', 40))
        ->and(loggedProps()['platform'])->toBe('android');
});

it('stores the fingerprint of app_error and never its message or source', function (): void {
    $this->logger->record($this->user, ActionChannel::App, 'app_error', ['v' => 'b42', 'error' => [
        'kind' => 'render', 'name' => 'TypeError', 'message' => 'x is undefined', 'source' => 'https://app.homi.uz/_next/a.js',
        'stage' => 'app', 'screen' => 'listing', 'tg' => '8.0', 'platform' => 'ios',
    ]]);

    $row = ActionLogEntry::query()->sole();

    expect($row->error_fingerprint)->toBe(substr(hash('sha256', 'render|TypeError|x is undefined'), 0, 16))
        ->and(sortedProps($row->props))->toBe(sortedProps(['v' => 'b42', 'error' => ['kind' => 'render', 'name' => 'TypeError', 'stage' => 'app', 'screen' => 'listing', 'tg' => '8.0', 'platform' => 'ios']]))
        ->and((string) DB::table('user_action_log')->value('props'))->not->toContain('undefined')->not->toContain('_next');
});

it('gives the same error the same fingerprint, and another error another', function (): void {
    $error = fn (string $message, string $source): array => ['error' => ['kind' => 'error', 'name' => 'Error', 'message' => $message, 'source' => $source]];

    $this->logger->record($this->user, ActionChannel::App, 'app_error', $error('boom', 'a.js'));
    $this->logger->record($this->user, ActionChannel::App, 'app_error', $error('boom', 'b.js'));
    $this->logger->record($this->user, ActionChannel::App, 'app_error', $error('bang', 'a.js'));

    $prints = ActionLogEntry::query()->orderBy('id')->pluck('error_fingerprint')->all();

    expect($prints[0])->toBe($prints[1])->toHaveLength(16)->toMatch('/^[0-9a-f]{16}$/')
        ->and($prints[2])->not->toBe($prints[0])
        ->and(ActionLogEntry::query()->where('name', '!=', 'app_error')->whereNotNull('error_fingerprint')->exists())->toBeFalse();
});

it('drops a value with a phone, an e-mail or tgWebAppData whatever its key', function (string $value): void {
    $this->logger->record($this->user, ActionChannel::App, 'app_launch', ['platform' => $value, 'v' => $value, 'tg' => '8.0', 'entry' => 'menu']);

    expect(loggedProps())->toBe(sortedProps(['entry' => 'menu', 'tg' => '8.0']));
})->with([
    'a synthetic Uzbek phone' => '+998 00 765 43 21',
    'a phone without a plus' => '998007654321',
    'another country\'s phone' => '+44 20 7946 0958',
    'an e-mail' => 'someone@example.org',
    'launch data' => '#tgWebAppData=query_id%3DAAH',
    'auth_date' => 'auth_date=1700000000',
]);

it('judges an integer by its decimal form: a listing number that reads as a phone is dropped', function (): void {
    $this->logger->record($this->user, ActionChannel::App, 'listing_shared', ['listing_id' => 998007654321]);

    expect(loggedProps())->toBe([]);
});

it('writes many events in one insert, leaving out the unknown names', function (): void {
    $inserts = new ArrayObject;
    DB::listen(function (QueryExecuted $query) use ($inserts): void {
        if (str_starts_with(strtolower($query->sql), 'insert into "user_action_log"')) {
            $inserts[] = $query->sql;
        }
    });

    $written = $this->logger->recordMany($this->user, ActionChannel::Bot, [
        ['name' => 'listing_shared', 'props' => ['listing_id' => 1]],
        ['name' => 'not_in_catalogue'],
        ['name' => 'follow_prompt_shown'],
        ['name' => 'contact_write', 'props' => ['listing_id' => 3, 'extra' => 'x']],
    ]);

    expect($written)->toBe(3)
        ->and($inserts)->toHaveCount(1)
        ->and(ActionLogEntry::query()->orderBy('id')->get(['name', 'channel', 'props'])->toArray())->toBe([
            ['name' => 'listing_shared', 'channel' => 'bot', 'props' => ['listing_id' => 1]],
            ['name' => 'follow_prompt_shown', 'channel' => 'bot', 'props' => []],
            ['name' => 'contact_write', 'channel' => 'bot', 'props' => ['listing_id' => 3]],
        ]);
});

it('sends no insert when no event of many is known', function (): void {
    expect($this->logger->recordMany($this->user, ActionChannel::App, [['name' => 'nope']]))->toBe(0)
        ->and(ActionLogEntry::query()->count())->toBe(0);
});

it('records the bot channel', function (): void {
    expect($this->logger->record($this->user, ActionChannel::Bot, 'chat_access_allowed'))->toBeTrue()
        ->and(ActionLogEntry::query()->sole()->channel)->toBe('bot');
});

it('stores empty props as the JSON object {}, never a list', function (): void {
    $this->logger->record($this->user, ActionChannel::App, 'home_screen_added', ['unknown' => 1]);

    expect(json_decode((string) DB::table('user_action_log')->value('props')))->toEqual(new stdClass)
        ->and(str_replace(' ', '', (string) DB::table('user_action_log')->value('props')))->toBe('{}');
});

it('stamps the server\'s receipt time in UTC, or the given moment', function (): void {
    $this->logger->record($this->user, ActionChannel::App, 'home_screen_added');
    $at = CarbonImmutable::now()->subMinutes(5)->setTimezone('Asia/Tashkent');
    $this->logger->record($this->user, ActionChannel::App, 'home_screen_closed', [], $at);

    $rows = ActionLogEntry::query()->orderBy('id')->get();

    expect($rows[0]->created_at->equalTo(CarbonImmutable::now()))->toBeTrue()
        ->and($rows[1]->created_at->equalTo($at))->toBeTrue();
});

it('answers false and leaves the caller\'s transaction going when the write is refused, logging ids only', function (): void {
    $lines = new ArrayObject;
    Log::listen(function (MessageLogged $entry) use ($lines): void {
        $lines[] = [$entry->level, $entry->message, $entry->context];
    });

    DB::transaction(function (): void {
        $other = User::factory()->create();
        Schema::rename('user_action_log', 'user_action_log_away');

        try {
            expect($this->logger->record($this->user, ActionChannel::App, 'listing_shared', ['listing_id' => 777123]))->toBeFalse();
        } finally {
            Schema::rename('user_action_log_away', 'user_action_log');
        }

        $other->forceFill(['language_code' => 'uz'])->save();
    });

    expect(User::query()->where('language_code', 'uz')->count())->toBe(1)
        ->and($lines)->toHaveCount(1)
        ->and($lines[0][0])->toBe('error')
        ->and(array_keys($lines[0][2]))->toBe(['user_id', 'names', 'exception', 'sqlstate'])
        ->and($lines[0][2]['names'])->toBe(['listing_shared'])
        ->and(json_encode($lines[0][2]))->not->toContain('777123');
});

it('drops a string that holds the user\'s own Telegram id, a Telegram username, launch data, a JWT or a Sanctum token', function (Closure $value): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => 5512345678]);
    $text = $value($user);

    app(ActionLogger::class)->record($user, ActionChannel::App, 'app_error', ['error' => ['name' => $text, 'screen' => $text, 'kind' => 'render']]);

    expect(ActionLogEntry::query()->sole()->props)->toBe(['error' => ['kind' => 'render']])
        ->and(app(ActionLogger::class)->clean('app_error', ['error' => ['name' => $text]], $user)['props'])->toBe([]);
})->with([
    'own telegram id' => [fn (User $user): string => (string) $user->telegram_user_id],
    'own telegram id in text' => [fn (User $user): string => 'uid '.$user->telegram_user_id.' failed'],
    'telegram username' => [fn (): string => '@Ivan_Petrov_1990'],
    'initData user' => [fn (): string => 'user=%7B%22id%22%3A1%2C%22first'],
    'initData hash' => [fn (): string => 'hash=c501b71e775f74ce10e377dea85a7ea2'],
    'initData signature' => [fn (): string => 'x&signature=Zm9vYmFy'],
    'jwt' => [fn (): string => 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.c2lnbmF0dXJl'],
    'sanctum token' => [fn (User $user): string => $user->createToken('miniapp')->plainTextToken],
]);

it('keeps a string with another number of the same length and an e-mail-free text', function (): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => 5512345678]);

    app(ActionLogger::class)->record($user, ActionChannel::App, 'app_error', ['error' => ['name' => 'TypeError 5512345679', 'screen' => 'feed']]);

    expect(ActionLogEntry::query()->sole()->props)->toBe(['error' => ['name' => 'TypeError 5512345679', 'screen' => 'feed']]);
});

it('drops an integer whose decimal form is a phone number, and keeps listing numbers and durations', function (): void {
    $user = User::factory()->telegram()->create();

    app(ActionLogger::class)->record($user, ActionChannel::App, 'app_opened', ['listing_id' => 998901234567, 'ms' => 901234567]);
    app(ActionLogger::class)->record($user, ActionChannel::App, 'app_opened', ['listing_id' => 10000001, 'ms' => 1500]);

    expect(ActionLogEntry::query()->orderBy('id')->pluck('props')->all())->toEqual([[], ['listing_id' => 10000001, 'ms' => 1500]]);
});

it('writes the log at a frozen month far from the real one once ActionLogPartitions covers it', function (): void {
    Date::setTestNow(CarbonImmutable::now()->utc()->startOfMonth()->subMonthsNoOverflow(7)->addDays(3));
    ActionLogPartitions::cover(now());

    expect(app(ActionLogger::class)->record($this->user, ActionChannel::App, 'listing_shared', ['listing_id' => 1]))->toBeTrue()
        ->and(ActionLogEntry::query()->sole()->created_at->format('Y-m'))->toBe(now()->utc()->format('Y-m'));
});
