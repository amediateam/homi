<?php

use App\Enums\Telegram\ConversationKind;
use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\ActionLogEntry;
use App\Models\Radar;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Identity\UserResolver;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Handlers\StaleCallbackHandler;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\HandlerRegistry;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Bot\ActionLogTestDatabase;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-51, "Outdated buttons" rows 1–7 and router case 14 (BOT-023, TXT-BOT-039, BR-BOT-009, SEC-REQ-014): a button the
 * bot no longer stands behind gets the alert «Форма устарела — начните заново: /new», loses its keyboard and changes
 * nothing — superseded, expired or lost conversations, forged data, another user's radar, a deleted message and a
 * late answer. The toy handlers are defined here only.
 */

final class StaleProbe
{
    /** @var list<string> */
    public static array $handled = [];
}

/** A wizard button: accepted only while its sid is the current conversation's. */
final class StaleWizardHandler implements CallbackHandler
{
    public function accepts(BotContext $ctx, CallbackPayload $p): bool
    {
        return isset($p->args[0]) && $ctx->conversation()->matches($p->args[0]);
    }

    public function handle(BotContext $ctx, CallbackPayload $p): array
    {
        StaleProbe::$handled[] = 'wz:'.implode(':', $p->args);

        return [new Toast('ok')];
    }
}

/** A radar button that the router may dispatch only for the actor's own radar. */
final class StaleRadarHandler implements CallbackHandler
{
    public function accepts(BotContext $ctx, CallbackPayload $p): bool
    {
        return count($p->args) === 2 && $ctx->user->radars()->whereKey($p->args[0])->exists();
    }

    public function handle(BotContext $ctx, CallbackPayload $p): array
    {
        $radar = $ctx->user->radars()->whereKey($p->args[0])->first();

        if ($radar === null) {
            return StaleCallbackHandler::replies($ctx->locale);
        }

        StaleProbe::$handled[] = 'sb:'.$radar->getKey();
        $radar->delete();

        return [];
    }
}

beforeEach(function (): void {
    ActionLogTestDatabase::ignoreTestTransaction();
    config(['brand.bot_username' => 'homi_test_bot']);
    Queue::fake();
    StaleProbe::$handled = [];
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
    $this->registry = (new HandlerRegistry)->callback('wz', StaleWizardHandler::class)->callback('sb', StaleRadarHandler::class);
    app()->instance(HandlerRegistry::class, $this->registry);
    $this->user = app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID, 'ru', false, false);
    $this->conversation = ConversationStore::for($this->user->id);
});

/**
 * Posts a button press and returns the ledger row, writes outside the ledger, user and action log, and the update.
 */
function pressStale(string $data, int $messageId = 501, string $locale = 'ru'): array
{
    $update = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, $locale)->callback($data, $messageId);
    (new UpdateFactory)->post($update)->assertOk();
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1
            && preg_match('/"?(telegram_updates|users)"?\s/i', $query->sql) !== 1
            && preg_match('/^insert into "user_action_log"\s/i', $query->sql) !== 1) {
            $writes[] = $query->sql;
        }
    });
    app()->call([new ProcessTelegramUpdateJob(123456789, $update['update_id']), 'handle']);

    return [TelegramUpdate::query()->where('update_id', $update['update_id'])->sole(), $writes, $update];
}

function expectCallbackLog(string $outcome, ?string $action = null): void
{
    expect(ActionLogEntry::query()->get(['name', 'channel', 'props'])->toArray())->toBe([[
        'name' => 'bot_callback',
        'channel' => 'bot',
        'props' => [...($action === null ? [] : ['action' => $action]), 'outcome' => $outcome],
    ]]);
}

function expectStale(FakeBotApi $api, array $update, int $messageId = 501, string $locale = 'ru'): void
{
    expect($api->calls())->toBe([
        ['answerCallbackQuery', ['callback_query_id' => $update['callback_query']['id'], 'text' => BotText::plain('stale.alert', [], $locale), 'show_alert' => true]],
        ['editMessageReplyMarkup', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'message_id' => $messageId, 'reply_markup' => ['inline_keyboard' => []]]],
    ]);
    $api->assertNoViolations();
}

it('accepts the button of the current conversation (the control case)', function (): void {
    $sid = $this->conversation->begin(ConversationKind::WizardNew, 501)->sid;

    [$row, $writes] = pressStale("k1:wz:{$sid}:s3:any");

    expect(StaleProbe::$handled)->toBe(["wz:{$sid}:s3:any"])
        ->and($this->api->methods())->toBe(['answerCallbackQuery'])
        ->and($row->status)->toBe(TelegramUpdateStatus::Done)
        ->and($writes)->toBe([]);
    expectCallbackLog('ok', 'wz');
});

it('treats the button of a replaced conversation as outdated (row 1)', function (string $locale): void {
    $old = $this->conversation->begin(ConversationKind::WizardNew, 501)->sid;
    $this->conversation->begin(ConversationKind::Owner, 502);

    [$row, $writes, $update] = pressStale("k1:wz:{$old}:s3:any", locale: $locale);

    expectStale($this->api, $update, locale: $locale);
    expect(StaleProbe::$handled)->toBe([])
        ->and($writes)->toBe([])
        ->and($this->conversation->current()?->kind)->toBe(ConversationKind::Owner);
    expectCallbackLog('stale', 'wz');
})->with(['ru', 'uz', 'en']);

it('treats the button of a conversation idle longer than the TTL as outdated (row 2)', function (string $locale): void {
    $sid = $this->conversation->begin(ConversationKind::WizardNew, 501)->sid;
    $this->travel(1801)->seconds();

    [, $writes, $update] = pressStale("k1:wz:{$sid}:s3:any", locale: $locale);

    expectStale($this->api, $update, locale: $locale);
    expect(StaleProbe::$handled)->toBe([])->and($writes)->toBe([]);
    expectCallbackLog('stale', 'wz');
})->with(['ru', 'uz', 'en']);

it('treats a button as outdated after the state was lost (row 3)', function (string $locale): void {
    $sid = $this->conversation->begin(ConversationKind::WizardNew, 501)->sid;
    Cache::store('array')->flush();

    [, $writes, $update] = pressStale("k1:wz:{$sid}:s3:any", locale: $locale);

    expectStale($this->api, $update, locale: $locale);
    expect(StaleProbe::$handled)->toBe([])->and($writes)->toBe([]);
    expectCallbackLog('stale', 'wz');
})->with(['ru', 'uz', 'en']);

it('treats forged, truncated, long, unknown and other-version data as outdated (row 4)', function (string $data, ?string $action = null): void {
    [$row, $writes, $update] = pressStale($data);

    expectStale($this->api, $update);
    expect(StaleProbe::$handled)->toBe([])
        ->and($writes)->toBe([])
        ->and($row->status)->toBe(TelegramUpdateStatus::Done);
    expectCallbackLog('stale', $action);
})->with([
    'garbage' => ['garbage'],
    'truncated' => ['k1:'],
    '65 bytes' => ['k1:sb:'.str_repeat('a', 26).':'.str_repeat('b', 26).':abcde'],
    'unknown action' => ['k1:zz:1'],
    'another version' => ['k2:wz:abcdef:s3:any'],
    'legacy data' => ['noop:1'],
    'not accepted' => ['k1:sb:onlyone', 'sb'],
]);

it('treats a radar of another user as outdated and leaves it unchanged (row 5)', function (string $locale): void {
    $other = User::factory()->telegram()->create();
    $radar = Radar::factory()->for($other)->create();

    [, $writes, $update] = pressStale('k1:sb:'.$radar->getKey().':dl', locale: $locale);

    expectStale($this->api, $update, locale: $locale);
    expect(StaleProbe::$handled)->toBe([])
        ->and($writes)->toBe([])
        ->and(Radar::query()->whereKey($radar->getKey())->exists())->toBeTrue();
    expectCallbackLog('stale', 'sb');
})->with(['ru', 'uz', 'en']);

it('shows the alert for a deleted message and ignores the failed removal (row 6)', function (): void {
    $this->api->answer('editMessageReplyMarkup', FakeBotApi::error(400, 'Bad Request: message to edit not found'));

    [$row, , $update] = pressStale('garbage');

    expectStale($this->api, $update);
    expect($row->status)->toBe(TelegramUpdateStatus::Done);
    expectCallbackLog('stale');
});

it('ignores an answer that came too late, still removes the keyboard and ends done (row 7)', function (): void {
    $this->api->answer('answerCallbackQuery', FakeBotApi::error(400, 'Bad Request: query is too old and response timeout expired or query ID is invalid'));

    [$row, , $update] = pressStale('garbage');

    expect($this->api->methods())->toBe(['answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and($row->status)->toBe(TelegramUpdateStatus::Done);
    expectCallbackLog('stale');
});

it('gives the replies of an object that was not found, with or without the keyboard removal', function (): void {
    expect(StaleCallbackHandler::replies('uz'))->toHaveCount(2)
        ->and(StaleCallbackHandler::replies('en', removeKeyboard: false))->toHaveCount(1)
        ->and(StaleCallbackHandler::replies('en', removeKeyboard: false)[0]->text)->toBe(BotText::plain('stale.alert', [], 'en'));
});

it('stays silent for an outdated button while no handler is registered', function (): void {
    app()->instance(HandlerRegistry::class, new HandlerRegistry);

    [, , $update] = pressStale('garbage');

    expect($this->api->calls())->toBe([['answerCallbackQuery', ['callback_query_id' => $update['callback_query']['id']]]]);
    expect(ActionLogEntry::query()->count())->toBe(0);
});
