<?php

use App\Enums\Access\AccessGrantState;
use App\Enums\Telegram\ConversationKind;
use App\Events\Privacy\UserErased;
use App\Jobs\Privacy\EraseUserFromBot;
use App\Jobs\Telegram\ParseUserQuery;
use App\Jobs\Telegram\SendStarterList;
use App\Models\AccessGrant;
use App\Models\ErasureRequest;
use App\Models\LlmCall;
use App\Models\OwnerVerification;
use App\Models\Radar;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Privacy\ErasureService;
use App\Services\Telegram\BotUserState;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Services\Telegram\PhoneHmac;
use App\Telegram\Client\TelegramException;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Handlers\UserQueryAnswer;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\PrivacyText;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\CallQueuedHandler;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Storage\EntryModel;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\Watchers\CacheWatcher;
use Laravel\Telescope\Watchers\ClientRequestWatcher;
use Laravel\Telescope\Watchers\EventWatcher;
use Laravel\Telescope\Watchers\ExceptionWatcher;
use Laravel\Telescope\Watchers\JobWatcher;
use Laravel\Telescope\Watchers\LogWatcher;
use Laravel\Telescope\Watchers\QueryWatcher;
use Tests\Support\Bot\ActionLogTestDatabase;
use Tests\Support\DatabaseScan;
use Tests\Support\ErasureFixtures;
use Tests\Support\FailingCacheStore;
use Tests\Support\NoTrace;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-56, "Tests" row 7 (BOT-080, TXT-BOT-084; SEC-REQ-039, SEC-REQ-047; decisions 5, 6 and L6): «Удалить мои данные».
 * `dl` asks with `🗑 Да, удалить всё` (style `danger`) · `✖️ Отмена`; `dln` restores the button; `dly` on the message
 * of the open confirmation queues WP-89’s bot erasure and shows `privacy.deleting`. The job erases through
 * WP-47’s `ErasureService`, resets the chat’s menu and edits the message into `privacy.deleted`. The user is WP-47's user with every relation
 * (`ErasureFixtures::fullUser()`: a radar, favourites, an owner verification, delivered cards, an outbox row …) plus
 * WP-55's daily query bucket and its notice, a query claim `bot:query:<id>:<message>`, a card memo and the bot's other
 * keys. Afterwards no table or JSON column holds the user id or the Telegram id (`DatabaseScan`), no cache key names
 * the user id, `llm_calls` holds nothing that links to the user, and PostHog got one person deletion request; no log
 * line and no job payload of the deletion holds the Telegram id. The erasure runs before the menu reset (security review
 * S14). A second confirm, an older message and a forged press get the outdated alert; a press after the erasure makes
 * no user (S13); a held job sends nothing; `/start` afterwards is a new user; a PostHog failure or a blocked chat does
 * not stop the erasure; a user an operator blocked can erase his data and stays blocked (S2, DEC-116).
 */

const PRIVACY_POSTHOG = 'https://eu.posthog.com/api/projects/4242/persons/bulk_delete';

beforeEach(function (): void {
    ActionLogTestDatabase::ignoreTestTransaction();
    Http::preventStrayRequests();
    Storage::fake('erasure-ledger');
    Storage::fake('public');
    Storage::fake('tmp');
    config([
        'brand.bot_username' => 'homi_test_bot',
        'erasure.subject_key' => ErasureFixtures::KEY,
        'erasure.ledger_disk' => 'erasure-ledger',
        'votes.thresholds.rented' => 2.0,
        'votes.min_voters.rented' => 2,
        'analytics.posthog.api_host' => 'https://eu.posthog.com',
        'analytics.posthog.project_id' => '4242',
        'analytics.posthog.personal_api_key' => 'phx_test_personal_key',
    ]);
    $this->api = FakeBotApi::install();
    Http::fake([PRIVACY_POSTHOG => Http::response(['persons_found' => 1, 'persons_queued_for_deletion' => 1, 'deletion_errors' => []], 202)]);
    $this->subject = ErasureFixtures::fullUser();
    $this->factory = (new UpdateFactory)->fromUser(ErasureFixtures::TELEGRAM_ID, 'ru');
    $this->critical = [];
    Event::listen(MessageLogged::class, function (MessageLogged $logged): void {
        if (in_array($logged->level, ['critical', 'alert', 'emergency', 'error'], true)) {
            $this->critical[] = $logged->message;
        }
    });
});

/** Sends `/privacy` and answers the id of the message that carries the delete button. */
function privacyPolicy(UpdateFactory $factory, FakeBotApi $api): int
{
    $factory->post($factory->command('/privacy'))->assertOk();

    return (int) $api->result((int) array_key_last($api->calls()))['message_id'];
}

/** @return list<array{0: string, 1: array<string, mixed>}> the calls after the first `$from` */
function privacyCallsFrom(FakeBotApi $api, int $from): array
{
    return array_slice($api->calls(), $from);
}

/**
 * WP-55's and the bot's state of the user outside the database (decision L6): the daily query bucket and its notice,
 * a query claim of a real message, a card memo and an album lock of a delivered card pressed within the hour, the
 * limiter buckets of a real text and their `:noticed` marks, the radar-soon mark, the tip stamp, the hand-off buckets,
 * the poll lock (R9).
 *
 * @return array{message: int}
 */
function privacySeedBotState(UpdateFactory $factory): array
{
    $id = ErasureFixtures::USER_ID;
    $text = $factory->text('двушка в Юнусабаде до 600$');
    $factory->post($text)->assertOk();
    $factory->post($factory->callback('k1:nop', 7001))->assertOk();
    $message = (int) $text['message']['message_id'];

    RateLimiter::hit(UserQueryAnswer::dailyKey($id), 86_400);
    RateLimiter::hit(UserQueryAnswer::dailyKey($id), 86_400);
    Cache::put(UserQueryAnswer::dailyNoticeKey($id), 1, 600);
    Cache::add("bot:query:{$id}:{$message}", 1, 3600);
    Cache::put("bot:cd:latest:{$id}:100001:fv", 42, 3600);
    Cache::lock("bot:album:{$id}:100001", 30)->get();
    Cache::add('bot:wz:tip:'.$id, 1, 60);
    RateLimiter::hit('bot:handoff:minute:'.$id, 60);
    RateLimiter::hit('bot:handoff:day:'.$id, 86_400);
    RateLimiter::hit("bot:{$id}:out_of_scope", 60);
    Cache::lock('bot:fp:lock:'.$id, 30)->get();
    Cache::add("bot:{$id}:radar_soon", 1, 60);

    foreach (['all', 'free_text', 'voice', 'interactive'] as $class) {
        Cache::put("bot:{$id}:{$class}:noticed", 1, 60);
    }

    return ['message' => $message];
}

/** @return list<string> the keys and locks of both cache stores that name the user id as a segment */
function privacyUserKeys(): array
{
    $pattern = '/(^|:)'.ErasureFixtures::USER_ID.'(:|$)/';
    $found = [];

    foreach ([Cache::store()->getStore(), Cache::store(config('telegram.conversation.store'))->getStore()] as $store) {
        $keys = [...array_keys(method_exists($store, 'all') ? $store->all(false) : []), ...array_keys(property_exists($store, 'locks') ? $store->locks : [])];

        foreach ($keys as $key) {
            if (preg_match($pattern, (string) $key) === 1) {
                $found[] = (string) $key;
            }
        }
    }

    return array_values(array_unique($found));
}

function privacyPostHogRequests(): int
{
    return count(Http::recorded(fn (Request $request): bool => $request->url() === PRIVACY_POSTHOG));
}

it('asks first: the policy message becomes privacy.delete_confirm with 🗑 Да, удалить всё (danger) · ✖️ Отмена, silently', function (): void {
    $policy = privacyPolicy($this->factory, $this->api);
    $from = count($this->api->calls());

    $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();

    $calls = privacyCallsFrom($this->api, $from);
    expect(array_column($calls, 0))->toBe(['answerCallbackQuery', 'editMessageText'])
        ->and(array_keys($calls[0][1]))->toBe(['callback_query_id'])
        ->and($calls[1][1])->toMatchArray(['message_id' => $policy, 'text' => BotText::get('privacy.delete_confirm')])
        ->and($calls[1][1]['reply_markup'])->toBe(['inline_keyboard' => [[
            ['text' => BotText::plain('privacy.delete_yes'), 'callback_data' => 'k1:pv:dly', 'style' => 'danger'],
            ['text' => BotText::plain('privacy.delete_cancel'), 'callback_data' => 'k1:pv:dln'],
        ]]])
        ->and(ConversationStore::for(ErasureFixtures::USER_ID)->current()?->kind)->toBe(ConversationKind::PrivacyDelete)
        ->and(ConversationStore::for(ErasureFixtures::USER_ID)->current()?->messageId)->toBe($policy);
    $this->api->assertNoViolations();
});

it('restores the button on ✖️ Отмена and deletes nothing', function (): void {
    $policy = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();
    $from = count($this->api->calls());

    $this->factory->post($this->factory->callback('k1:pv:dln', $policy))->assertOk();

    $calls = privacyCallsFrom($this->api, $from);
    $messages = app(PrivacyText::class)->messages('ru');
    expect(array_column($calls, 0))->toBe(['answerCallbackQuery', 'editMessageText'])
        ->and($calls[1][1]['text'])->toBe(end($messages)->toHtml())
        ->and($calls[1][1]['reply_markup']['inline_keyboard'][0][0]['callback_data'])->toBe('k1:pv:dl')
        ->and(User::query()->whereKey(ErasureFixtures::USER_ID)->exists())->toBeTrue()
        ->and(ErasureRequest::query()->count())->toBe(0)
        ->and(ConversationStore::for(ErasureFixtures::USER_ID)->current())->toBeNull();
});

it('erases a user with every relation and the bot state of WP-53 … WP-56: nothing left in any table, cache key or llm_calls row, one PostHog request', function (): void {
    Queue::fake([ParseUserQuery::class]);
    $seeded = privacySeedBotState($this->factory);
    LlmCall::factory()->create();
    $id = ErasureFixtures::USER_ID;
    $sid = ConversationStore::for($id)->begin(ConversationKind::WizardNew, 1)->sid;
    Cache::put("bot:wz:saved:{$id}:{$sid}", 1, 1800);
    Cache::put("bot:wz:saving:{$id}:{$sid}", 1, 3600);
    Cache::lock("bot:wz:lock:{$id}:{$sid}", 30)->get();
    $policy = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();

    expect(privacyUserKeys())->toContain("bot:{$id}:radar_soon", "bot:{$id}:all:noticed", "bot:{$id}:free_text:noticed", "bot:{$id}:voice:noticed", "bot:{$id}:interactive:noticed")
        ->and(privacyUserKeys())->toContain(UserQueryAnswer::dailyKey($id), UserQueryAnswer::dailyNoticeKey($id), "bot:query:{$id}:{$seeded['message']}", "bot:cd:latest:{$id}:100001:fv", "bot:{$id}:free_text", "bot:wz:saved:{$id}:{$sid}", "bot:wz:lock:{$id}:{$sid}")
        ->and(ConversationStore::for($id)->current()?->data)->toBe(['replaced_sid' => $sid])
        ->and(OwnerVerification::query()->where('user_id', $id)->count())->toBe(1)
        ->and(TelegramUpdate::query()->forUser(ErasureFixtures::TELEGRAM_ID)->count())->toBeGreaterThan(2);
    $from = count($this->api->calls());

    $this->factory->post($this->factory->callback('k1:pv:dly', $policy))->assertOk();

    $calls = privacyCallsFrom($this->api, $from);
    expect(array_column($calls, 0))->toBe(['answerCallbackQuery', 'editMessageText', 'deleteMyCommands', 'editMessageText'])
        ->and($calls[1][1])->toMatchArray(['message_id' => $policy, 'text' => BotText::get('privacy.deleting')])
        ->and($calls[2][1])->toBe(['scope' => ['type' => 'chat', 'chat_id' => ErasureFixtures::TELEGRAM_ID]])
        ->and($calls[3][1])->toMatchArray(['message_id' => $policy, 'text' => BotText::get('privacy.deleted'), 'reply_markup' => ['inline_keyboard' => []]])
        ->and(DatabaseScan::find(ErasureFixtures::needles($this->subject['user'])))->toBe([])
        ->and(User::query()->whereKey($id)->exists())->toBeFalse()
        ->and(OwnerVerification::query()->count())->toBe(0)
        ->and(Radar::query()->where('user_id', $id)->count())->toBe(0)
        ->and(ErasureRequest::query()->sole()->source)->toBe('bot')
        ->and(privacyUserKeys())->toBe([])
        ->and(RateLimiter::attempts(UserQueryAnswer::dailyKey($id)))->toBe(0)
        ->and(Cache::has(UserQueryAnswer::dailyNoticeKey($id)))->toBeFalse()
        ->and(Cache::has("bot:query:{$id}:{$seeded['message']}"))->toBeFalse()
        ->and(LlmCall::query()->count())->toBe(1)
        ->and(array_intersect(Schema::getColumnListing('llm_calls'), ['user_id', 'telegram_user_id', 'chat_id', 'input', 'text']))->toBe([])
        ->and(privacyPostHogRequests())->toBe(1)
        ->and($this->critical)->toBe([])
        ->and(DB::table('failed_jobs')->count())->toBe(0);
    $this->api->assertNoViolations();
});

it('resets the bot state for an erasure of another source too: the conversation and the limiter buckets go', function (string $source): void {
    $policy = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();

    expect(privacyUserKeys())->not->toBe([]);

    app(ErasureService::class)->erase($this->subject['user'], $source);

    expect(privacyUserKeys())->toBe([])
        ->and(ConversationStore::for(ErasureFixtures::USER_ID)->current())->toBeNull();
})->with(['operator', 'api']);

it('erases before it resets the menu, and finishes when the reset throws (S14)', function (bool $fails): void {
    $erasedAt = null;
    Event::listen(UserErased::class, function () use (&$erasedAt): void {
        $erasedAt = count($this->api->calls());
    });

    if ($fails) {
        $this->api->answer('deleteMyCommands', FakeBotApi::serverError(), FakeBotApi::serverError(), FakeBotApi::serverError());
    }

    $policy = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();
    $from = count($this->api->calls());

    $this->factory->post($this->factory->callback('k1:pv:dly', $policy))->assertOk();

    $reset = array_search('deleteMyCommands', array_column($this->api->calls(), 0), true);
    expect($erasedAt)->toBe($from + 2)
        ->and($reset)->toBeGreaterThanOrEqual($erasedAt)
        ->and(User::query()->whereKey(ErasureFixtures::USER_ID)->exists())->toBeFalse()
        ->and($this->api->calls()[array_key_last($this->api->calls())])->toMatchArray([0 => 'editMessageText'])
        ->and($this->api->calls()[array_key_last($this->api->calls())][1])->toMatchArray(['text' => BotText::get('privacy.deleted')]);
})->with(['menu reset answers' => false, 'menu reset fails' => true]);

it('makes no user for a press after the erasure — a stray confirm or an old card button — and answers it as outdated (S13)', function (string $data): void {
    $policy = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();
    $this->factory->post($this->factory->callback('k1:pv:dly', $policy))->assertOk();
    $from = count($this->api->calls());
    $users = User::query()->count();

    $this->factory->post($this->factory->callback($data, $data === 'k1:pv:dly' ? $policy : 7001))->assertOk();

    $calls = privacyCallsFrom($this->api, $from);
    expect(User::query()->count())->toBe($users)
        ->and(User::query()->where('telegram_user_id', ErasureFixtures::TELEGRAM_ID)->exists())->toBeFalse()
        ->and(array_column($calls, 0))->toBe(['answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and($calls[0][1])->toMatchArray(['text' => BotText::plain('stale.alert'), 'show_alert' => true])
        ->and($calls[1][1]['reply_markup'])->toBe(['inline_keyboard' => []])
        // The new press is a new update: only its own ledger row (WP-50, pruned after 14 days) names the chat.
        ->and(DatabaseScan::find(ErasureFixtures::needles($this->subject['user'])))->toBe(['telegram_updates.chat_id = 5550001234', 'telegram_updates.from_user_id = 5550001234'])
        ->and(TelegramUpdate::query()->count())->toBe(1);
})->with(['a stray confirm' => 'k1:pv:dly', 'an old card button' => 'k1:cd:256s:fv:100001']);

it('lets a user an operator blocked read the policy and erase his data; a later /start is still refused (S2, DEC-116)', function (): void {
    AccessGrant::query()->updateOrCreate(['user_id' => ErasureFixtures::USER_ID], ['state' => AccessGrantState::Blocked]);
    $policy = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();
    $this->factory->post($this->factory->callback('k1:pv:dly', $policy))->assertOk();

    expect(User::query()->whereKey(ErasureFixtures::USER_ID)->exists())->toBeFalse()
        ->and(ErasureRequest::query()->sole()->blocked_at)->not->toBeNull()
        ->and(DatabaseScan::find(ErasureFixtures::needles($this->subject['user'])))->toBe([]);

    $from = count($this->api->calls());
    $this->factory->post($this->factory->command('/start'))->assertOk();
    $this->factory->post($this->factory->command('/help'))->assertOk();

    $again = User::query()->where('telegram_user_id', ErasureFixtures::TELEGRAM_ID)->sole();
    expect(privacyCallsFrom($this->api, $from))->toBe([])
        ->and(AccessGrant::query()->where('user_id', $again->id)->sole()->state)->toBe(AccessGrantState::Blocked);
});

it('carries the session of a replaced wizard when «Удалить мои данные» is pressed again on a newer policy (R8)', function (): void {
    $id = ErasureFixtures::USER_ID;
    $sid = ConversationStore::for($id)->begin(ConversationKind::WizardNew, 1)->sid;
    $first = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $first))->assertOk();
    $second = privacyPolicy($this->factory, $this->api);

    $this->factory->post($this->factory->callback('k1:pv:dl', $second))->assertOk();

    expect(ConversationStore::for($id)->current()?->messageId)->toBe($second)
        ->and(ConversationStore::for($id)->current()?->data)->toBe(['replaced_sid' => $sid]);
});

it('erases once for two confirm presses: the second gets the outdated alert', function (): void {
    $policy = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();
    $this->factory->post($this->factory->callback('k1:pv:dly', $policy))->assertOk();
    $from = count($this->api->calls());

    $this->factory->post($this->factory->callback('k1:pv:dly', $policy))->assertOk();

    $calls = privacyCallsFrom($this->api, $from);
    expect($calls[0][0])->toBe('answerCallbackQuery')
        ->and($calls[0][1])->toMatchArray(['text' => BotText::plain('stale.alert'), 'show_alert' => true])
        ->and(array_column($calls, 0))->not->toContain('deleteMyCommands')
        ->and(ErasureRequest::query()->count())->toBe(1)
        ->and(privacyPostHogRequests())->toBe(1);
});

it('refuses a confirm on an older policy message, or forged without a confirmation, and deletes nothing', function (string $case): void {
    $older = privacyPolicy($this->factory, $this->api);
    $newer = privacyPolicy($this->factory, $this->api);

    if ($case === 'older message') {
        $this->factory->post($this->factory->callback('k1:pv:dl', $newer))->assertOk();
    }

    $from = count($this->api->calls());

    $this->factory->post($this->factory->callback($case === 'cancel without a confirmation' ? 'k1:pv:dln' : 'k1:pv:dly', $older))->assertOk();

    $calls = privacyCallsFrom($this->api, $from);
    expect($calls[0][1])->toMatchArray(['text' => BotText::plain('stale.alert'), 'show_alert' => true])
        ->and(array_column($calls, 0))->not->toContain('deleteMyCommands')
        ->and(array_column($calls, 0))->not->toContain('editMessageText')
        ->and(User::query()->whereKey(ErasureFixtures::USER_ID)->exists())->toBeTrue()
        ->and(ErasureRequest::query()->count())->toBe(0);
})->with(['older message', 'forged', 'cancel without a confirmation']);

it('treats other pv arguments as outdated', function (string $data): void {
    $policy = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();
    $from = count($this->api->calls());

    $this->factory->post($this->factory->callback($data, $policy))->assertOk();

    expect(privacyCallsFrom($this->api, $from)[0][1]['show_alert'] ?? false)->toBeTrue()
        ->and(User::query()->whereKey(ErasureFixtures::USER_ID)->exists())->toBeTrue();
})->with(['k1:pv', 'k1:pv:x', 'k1:pv:dly:1', 'k1:pv:DLY']);

it('lets a held job of the erased user send nothing', function (): void {
    $radar = Radar::query()->where('user_id', ErasureFixtures::USER_ID)->sole();
    $held = new SendStarterList(ErasureFixtures::USER_ID, (string) $radar->id, [100001], true);
    $policy = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();
    $this->factory->post($this->factory->callback('k1:pv:dly', $policy))->assertOk();
    $from = count($this->api->calls());

    app()->call([$held, 'handle']);

    expect(privacyCallsFrom($this->api, $from))->toBe([])
        ->and(DatabaseScan::find(ErasureFixtures::needles($this->subject['user'])))->toBe([]);
});

it('makes a later /start a new user with default settings', function (): void {
    $policy = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();
    $this->factory->post($this->factory->callback('k1:pv:dly', $policy))->assertOk();

    $this->factory->post($this->factory->command('/start'))->assertOk();

    $user = User::query()->where('telegram_user_id', ErasureFixtures::TELEGRAM_ID)->sole();
    expect($user->id)->not->toBe(ErasureFixtures::USER_ID)
        ->and($user->radars()->count())->toBe(0)
        ->and(OwnerVerification::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

it('completes the erasure while PostHog fails, and while the chat blocked the bot before the reply', function (string $case): void {
    if ($case === 'posthog down') {
        Http::fake([PRIVACY_POSTHOG => fn () => throw new ConnectionException('down')]);
    }

    $policy = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();

    if ($case === 'chat blocked') {
        $this->api->answer('editMessageText', FakeBotApi::error(403, 'Forbidden: bot was blocked by the user'));
    }

    $this->factory->post($this->factory->callback('k1:pv:dly', $policy))->assertOk();

    expect(User::query()->whereKey(ErasureFixtures::USER_ID)->exists())->toBeFalse()
        ->and(ErasureRequest::query()->count())->toBe(1)
        ->and(DatabaseScan::find(ErasureFixtures::needles($this->subject['user'])))->toBe([])
        ->and(DB::table('failed_jobs')->count())->toBe(0);
})->with(['posthog down', 'chat blocked']);

it('writes no Telegram id of the erased user to a log line or a job payload during and after the deletion, the menu reset failing too', function (): void {
    $logs = [];
    $payloads = [];
    $policy = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();
    $this->api->answer('deleteMyCommands', FakeBotApi::error(400, 'Bad Request: chat not found'));
    Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$logs): void {
        $logs[] = $logged->message.' '.NoTrace::text($logged->context);
    });
    Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$payloads): void {
        $payloads[] = ['name' => $event->job->resolveName(), 'body' => NoTrace::text($event->job->getRawBody())];
    });

    $this->factory->post($this->factory->callback('k1:pv:dly', $policy))->assertOk();

    $needle = (string) ErasureFixtures::TELEGRAM_ID;
    $names = array_column($payloads, 'name');
    expect(User::query()->whereKey(ErasureFixtures::USER_ID)->exists())->toBeFalse()
        ->and($logs)->not->toBeEmpty()
        ->and($names)->toContain('App\\Jobs\\Telegram\\ProcessTelegramUpdateJob', 'App\\Jobs\\Privacy\\RequestPostHogPersonDeletion')
        ->and(implode("\n", $logs))->not->toContain($needle)
        ->and(implode("\n", array_column($payloads, 'body')))->not->toContain($needle)
        ->and(DatabaseScan::find([ErasureFixtures::TELEGRAM_ID]))->toBe([]);
});

it('erases while the bot state cannot be read: one critical line with the hash prefix only, the erasure done', function (): void {
    $policy = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();
    FailingCacheStore::install('bot:conv:');
    config(['telegram.conversation.store' => 'failing']);
    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$lines): void {
        if ($logged->level === 'critical') {
            $lines[] = [$logged->message, $logged->context];
        }
    });

    app(ErasureService::class)->erase($this->subject['user'], 'operator');

    expect(User::query()->whereKey(ErasureFixtures::USER_ID)->exists())->toBeFalse()
        ->and(DatabaseScan::find(ErasureFixtures::needles($this->subject['user'])))->toBe([])
        ->and(array_column($lines, 0))->toContain('The bot state of an erased subject could not be read; its keys with a suffix expire by themselves.')
        ->and(array_values(array_diff(array_keys($lines[0][1]), ['request_id'])))->toBe(['subject'])
        ->and(strlen($lines[0][1]['subject']))->toBe(12);
});

it('leaves no trace of a shared contact or the Telegram id after the deletion: tables, Telescope, caches, logs, job payloads', function (): void {
    config(['telegram.phone_hmac_pepper' => str_repeat('d', 32), 'telescope.record_all' => true]);
    $contact = $this->factory->contact();
    $contact['message']['contact']['first_name'] = 'Zebulon';
    $contact['message']['contact']['last_name'] = 'Quixtafar';
    $contact['message']['contact']['vcard'] = "BEGIN:VCARD\nFN:Zebulon Quixtafar\nTEL:+998 00 000 00 01\nEND:VCARD";
    OwnerVerification::query()->delete();
    $this->factory->post($this->factory->command('/owner'))->assertOk();
    $this->factory->post($contact)->assertOk();
    $hash = PhoneHmac::of(UpdateFactory::PHONE);

    expect(OwnerVerification::query()->where('user_id', ErasureFixtures::USER_ID)->value('phone_hmac'))->toBe($hash);

    $logs = [];
    $payloads = [];
    Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$logs): void {
        $logs[] = $logged->message.' '.NoTrace::text($logged->context);
    });
    Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$payloads): void {
        $payloads[] = NoTrace::text($event->job->getRawBody());
    });

    foreach ([new JobWatcher, new LogWatcher, new CacheWatcher(['hidden' => []]), new EventWatcher(['ignore' => config('telescope.watchers.'.EventWatcher::class.'.ignore')]), new QueryWatcher(['slow' => 0]), new ExceptionWatcher, new ClientRequestWatcher([])] as $watcher) {
        $watcher->register(app());
    }

    Telescope::startRecording(loadMonitoredTags: false);

    try {
        $policy = privacyPolicy($this->factory, $this->api);
        $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();
        $this->factory->post($this->factory->callback('k1:pv:dly', $policy))->assertOk();
        Telescope::store(app(EntriesRepository::class));
    } finally {
        Telescope::stopRecording();
        Telescope::flushEntries();
    }

    $needles = [
        (string) ErasureFixtures::TELEGRAM_ID, UpdateFactory::PHONE, ltrim(UpdateFactory::PHONE, '+'), '+998 00 000 00 01', '000000001',
        'Zebulon', 'Quixtafar', $hash,
    ];
    $tables = [];

    foreach (Schema::getTableListing() as $table) {
        $name = str_contains($table, '.') ? substr($table, strrpos($table, '.') + 1) : $table;
        $tables[$name] = NoTrace::text(DB::table($name)->get()->map(fn (object $row): array => (array) $row)->all());
    }

    $caches = [Cache::store()->getStore(), Cache::store(config('telegram.conversation.store'))->getStore()];
    $cached = NoTrace::text(array_map(fn ($store): array => method_exists($store, 'all') ? $store->all(false) : [], $caches));

    expect(User::query()->whereKey(ErasureFixtures::USER_ID)->exists())->toBeFalse()
        ->and(EntryModel::query()->count())->toBeGreaterThan(0)
        ->and(EntryModel::query()->where('type', 'job')->get()->pluck('content.name')->all())->not->toContain(EraseUserFromBot::class)
        ->and($payloads)->not->toBeEmpty()
        ->and(array_keys($tables))->toContain('telescope_entries', 'owner_verifications', 'telegram_updates');

    foreach ($needles as $needle) {
        foreach ($tables as $table => $rows) {
            expect(str_contains($rows, $needle))->toBeFalse("The table {$table} holds «{$needle}».");
        }

        expect(implode("\n", $logs))->not->toContain($needle)
            ->and(implode("\n", $payloads))->not->toContain($needle)
            ->and($cached)->not->toContain($needle);
    }
});

it('queues one erasure from a confirmation and leaves the user active while it waits', function (): void {
    Queue::fake([EraseUserFromBot::class]);
    $policy = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();
    $from = count($this->api->calls());

    $this->factory->post($this->factory->callback('k1:pv:dly', $policy))->assertOk();

    Queue::assertPushedOn('default', EraseUserFromBot::class, fn (EraseUserFromBot $job): bool => $job->userId === ErasureFixtures::USER_ID && $job->afterCommit === true);
    $calls = privacyCallsFrom($this->api, $from);
    expect(array_column($calls, 0))->toBe(['answerCallbackQuery', 'editMessageText'])
        ->and($calls[1][1])->toMatchArray(['text' => BotText::get('privacy.deleting'), 'message_id' => $policy])
        ->and(ConversationStore::for(ErasureFixtures::USER_ID)->current())->toBeNull()
        ->and(User::query()->whereKey(ErasureFixtures::USER_ID)->exists())->toBeTrue()
        ->and(ErasureRequest::query()->count())->toBe(0);

    $this->factory->post($this->factory->callback('k1:pv:dly', $policy))->assertOk();
    $this->api->assertSent('answerCallbackQuery', ['text' => BotText::plain('stale.alert'), 'show_alert' => true]);
    Queue::assertPushedTimes(EraseUserFromBot::class, 1);

    $from = count($this->api->calls());
    $this->factory->post($this->factory->command('/start'))->assertOk();
    expect(array_column(privacyCallsFrom($this->api, $from), 0))->toContain('sendMessage');
});

it('reports a terminal erasure failure in the captured locale and keeps the data', function (): void {
    config(['erasure.tables.contact_requests.strategy' => 'invalid-test-strategy']);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
        if ($message->message === 'bot.privacy.erase_failed') {
            $logged[] = $message->context;
        }
    });
    $job = new EraseUserFromBot(ErasureFixtures::USER_ID, ErasureFixtures::TELEGRAM_ID, 7001, 'uz');

    try {
        app()->call([$job, 'handle']);
        test()->fail('The erasure should roll back.');
    } catch (LogicException $failure) {
        $job->failed($failure);
    }

    expect(User::query()->whereKey(ErasureFixtures::USER_ID)->exists())->toBeTrue()
        ->and(Radar::query()->where('user_id', ErasureFixtures::USER_ID)->exists())->toBeTrue()
        ->and(ErasureRequest::query()->count())->toBe(0)
        ->and($logged)->toBe([['class' => LogicException::class]])
        ->and(app(BotMetrics::class)->read('privacy_bot_erase_failed_total'))->toBe(['_' => 1]);
    $this->api->assertSent('editMessageText', ['text' => BotText::get('privacy.delete_failed', [], 'uz'), 'message_id' => 7001, 'reply_markup' => ['inline_keyboard' => []]]);
});

it('leaves a second confirmed request at its original message while the first waits', function (): void {
    Queue::fake([EraseUserFromBot::class]);

    $first = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $first))->assertOk();
    $this->factory->post($this->factory->callback('k1:pv:dly', $first))->assertOk();

    $second = privacyPolicy($this->factory, $this->api);
    expect($second)->not->toBe($first);
    $this->factory->post($this->factory->callback('k1:pv:dl', $second))->assertOk();
    $from = count($this->api->calls());

    $this->factory->post($this->factory->callback('k1:pv:dly', $second))->assertOk();

    Queue::assertPushedTimes(EraseUserFromBot::class, 1);
    $calls = privacyCallsFrom($this->api, $from);
    expect(array_column($calls, 0))->toBe(['answerCallbackQuery'])
        ->and($calls[0][1])->toMatchArray(['text' => 'Удаление уже идёт', 'show_alert' => true])
        ->and(ConversationStore::for(ErasureFixtures::USER_ID)->current()?->messageId)->toBe($second);
});

it('queues another privacy erasure immediately after a terminal failure', function (): void {
    Queue::fake([EraseUserFromBot::class]);
    $policy = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();
    $this->factory->post($this->factory->callback('k1:pv:dly', $policy))->assertOk();
    $job = Queue::pushed(EraseUserFromBot::class)->sole();
    app(CallQueuedHandler::class)->failed(['command' => serialize($job)], new RuntimeException('Simulated erasure failure'), 'privacy-test');

    $second = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $second))->assertOk();
    $this->factory->post($this->factory->callback('k1:pv:dly', $second))->assertOk();

    Queue::assertPushedTimes(EraseUserFromBot::class, 2);
    $this->api->assertSent('editMessageText', ['text' => BotText::get('privacy.deleting'), 'message_id' => $second]);
});

it('keeps the newer running mark when an older job fails late', function (): void {
    Queue::fake([EraseUserFromBot::class]);
    $request = function (): int {
        $policy = privacyPolicy($this->factory, $this->api);
        $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();
        $this->factory->post($this->factory->callback('k1:pv:dly', $policy))->assertOk();

        return $policy;
    };
    $request();
    $old = Queue::pushed(EraseUserFromBot::class)->sole();
    $this->travel(301)->seconds();
    $request();
    Queue::assertPushedTimes(EraseUserFromBot::class, 2);

    $old->failed(new RuntimeException('Simulated late erasure failure'));
    $request();

    Queue::assertPushedTimes(EraseUserFromBot::class, 2);
    [$last] = array_slice($this->api->calls(), -1);
    expect($last[0])->toBe('answerCallbackQuery')
        ->and($last[1])->toMatchArray(['text' => BotText::plain('privacy.delete_running'), 'show_alert' => true]);
});

it('reports an unconfirmed erasure when reading the user row throws', function (): void {
    Queue::fake([EraseUserFromBot::class]);
    $policy = privacyPolicy($this->factory, $this->api);
    $this->factory->post($this->factory->callback('k1:pv:dl', $policy))->assertOk();
    $this->factory->post($this->factory->callback('k1:pv:dly', $policy))->assertOk();
    $job = Queue::pushed(EraseUserFromBot::class)->sole();
    Log::spy();
    DB::connection()->beforeExecuting(static function (string $sql): void {
        if (str_contains($sql, 'select exists') && str_contains($sql, '"users"')) {
            throw new RuntimeException('Simulated unreadable database');
        }
    });

    $from = count($this->api->calls());
    $job->failed(new LogicException('Simulated erasure failure'));

    Log::shouldHaveReceived('warning')->once()->with('bot.privacy.erase_failed', ['class' => LogicException::class]);
    expect(app(BotMetrics::class)->read('privacy_bot_erase_failed_total'))->toBe(['_' => 1])
        ->and(BotUserState::startErasure(ErasureFixtures::USER_ID))->not->toBeNull();
    $this->api->assertSent('editMessageText', ['text' => BotText::get('privacy.delete_failed'), 'message_id' => $policy]);
    expect(array_column(privacyCallsFrom($this->api, $from), 0))->toBe(['editMessageText']);
});

it('keeps the successful erasure verdict when every Telegram edit fails', function (array|string $answer, ?int $delay): void {
    config(['telegram.http.retries' => 0]);
    Queue::fake();
    $this->api->answer('editMessageText', ...array_fill(0, 4, $answer));

    $failure = null;
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        $job = (new EraseUserFromBot(ErasureFixtures::USER_ID, ErasureFixtures::TELEGRAM_ID, 7001, 'en'))->withFakeQueueInteractions();
        try {
            app()->call([$job, 'handle']);
            expect($delay)->not->toBeNull();
            $job->assertReleased($delay);
        } catch (TelegramException $e) {
            expect($delay)->toBeNull();
            $job->assertNotReleased();
            $failure = $e;
        }
        expect(User::query()->whereKey(ErasureFixtures::USER_ID)->exists())->toBeFalse();
    }

    $job->failed($failure);

    $edits = array_values(array_filter($this->api->calls(), fn (array $call): bool => $call[0] === 'editMessageText'));
    expect(array_column(array_column($edits, 1), 'text'))->toBe(array_fill(0, 4, BotText::get('privacy.deleted', [], 'en')))
        ->and(ErasureRequest::query()->count())->toBe(1)
        ->and(app(BotMetrics::class)->read('privacy_bot_erase_failed_total'))->toBe([])
        ->and(app(BotMetrics::class)->read('privacy_bot_notify_failed_total'))->toBe(['_' => 1]);
})->with([
    'rate limited' => [FakeBotApi::tooManyRequests(45), 45],
    'rate limited above the cap' => [FakeBotApi::tooManyRequests(900), 120],
    'server error' => [FakeBotApi::serverError(), null],
    'transport error' => [FakeBotApi::connectionFailure(), null],
]);

it('finishes a retry whose prior attempt already erased the user', function (): void {
    app(ErasureService::class)->erase($this->subject['user'], 'bot');
    $job = new EraseUserFromBot(ErasureFixtures::USER_ID, ErasureFixtures::TELEGRAM_ID, 7001, 'en');

    app()->call([$job, 'handle']);

    expect(ErasureRequest::query()->count())->toBe(1);
    $this->api->assertSent('editMessageText', ['text' => BotText::get('privacy.deleted', [], 'en'), 'message_id' => 7001, 'reply_markup' => ['inline_keyboard' => []]]);
});
