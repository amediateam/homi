<?php

use App\Enums\ContactRequestStatus;
use App\Enums\Delivery\CardOrigin;
use App\Enums\Radar\HideRuleKind;
use App\Enums\RadarMode;
use App\Enums\Telegram\ConversationKind;
use App\Jobs\Privacy\EraseUserFromBot;
use App\Models\ActionLogEntry;
use App\Models\BotListingMessage;
use App\Models\ContactRequest;
use App\Models\ListingRef;
use App\Models\OwnerListing;
use App\Models\Radar;
use App\Models\RadarHideRule;
use App\Providers\TelegramServiceProvider;
use App\Services\Notices\ModerationNoticeRenderer;
use App\Services\Sources\Stub\StubListingSource;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Handlers\Card\CardCallback;
use App\Telegram\Handlers\SubsCommand;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\Html;
use App\Telegram\Rendering\ListingCardDataFactory;
use App\Telegram\Rendering\ListingCardRenderer;
use App\Telegram\Rendering\RadarTitle;
use App\Telegram\Rendering\RequestMessageRenderer;
use App\Telegram\Updates\HandlerRegistry;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Assert;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Bot\RadarScreens;
use Tests\Support\Bot\WizardHarness;
use Tests\Support\Telegram\UpdateFactory;

/**
 * Every `(action, op)` pair that carries a radar, request, listing, contact-request or conversation identifier (V7).
 *
 * @return array<string, array{0: string, 1: string}>
 */
function forgeryForeignOpCases(): array
{
    $pairs = [
        // Every `sb` verb (SubsCommand::OPS + DEV-033 verbs)
        ['sb', 'op'], ['sb', 'ps'], ['sb', 'on'], ['sb', 'dg'], ['sb', 'in'],
        ['sb', 'ra'], ['sb', 'ed'], ['sb', 'dl'], ['sb', 'dly'], ['sb', 'dln'],
        ['sb', 'hr'], ['sb', 'ray'], ['sb', 'rr'],
        // Every CardCallback operation (CardCallback::OPERATIONS)
        ['cd', 'map'], ['cd', 'ph'], ['cd', 'ct'], ['cd', 'fv'], ['cd', 'rt'], ['cd', 'ag'],
        ['cd', 'hs'], ['cd', 'hx'], ['cd', 'hc'], ['cd', 'hd'], ['cd', 'ha'],
        // Every `rq` verb (RequestMessageRenderer::ACTIONS)
        ['rq', 'gv'], ['rq', 'dc'], ['rq', 'rf'], ['rq', 'ra'], ['rq', 'ud'], ['rq', 'lt'],
        // `mo`, `pv`, `wz`, `tp`, `ln`
        ['mo', 'hd'], ['mo', 'hdy'], ['mo', 'hdn'],
        ['pv', 'dly'], ['pv', 'dln'],
        ['wz', 's1'], ['wz', 'bk'], ['wz', 'cx'], ['wz', 'ed'], ['wz', 'sv'],
        ['tp', 'in'], ['tp', 'dg'],
        ['ln', 'f'], ['ln', 's'], ['ln', 'n'],
    ];

    $cases = [];

    foreach ($pairs as [$action, $op]) {
        $cases["{$action}:{$op}"] = [$action, $op];
    }

    return $cases;
}

/**
 * Snapshot of every table in the schema except the explicit allow-list (V11).
 * For `user_action_log`, only rows belonging to other users (or null) are included; the actor's rows are excluded.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function forgerySchemaSnapshot(int $actorId): array
{
    $excluded = ['telegram_updates', 'cache', 'cache_locks', 'jobs', 'failed_jobs'];
    $partitioned = array_keys(Config::array('partitions.tables', []));
    $tables = Schema::getTableListing(schemaQualified: false);
    sort($tables);
    $snapshot = [];

    foreach ($tables as $table) {
        if (in_array($table, $excluded, true)) {
            continue;
        }

        if (preg_match('/^(.+)_y\d{4}m\d{2}$/', $table, $match) === 1 && in_array($match[1], $partitioned, true)) {
            continue;
        }

        $query = DB::table($table);

        if ($table === 'user_action_log') {
            $query->where(static function ($q) use ($actorId): void {
                $q->where('user_id', '!=', $actorId)->orWhereNull('user_id');
            });
        }

        $rows = $query->get()->map(static fn (object $row): array => (array) $row)->all();
        usort($rows, static fn (array $a, array $b): int => json_encode($a) <=> json_encode($b));
        $snapshot[$table] = $rows;
    }

    foreach (['radars', 'radar_hide_rules', 'contact_requests', 'owner_listings', 'bot_notices', 'user_action_log'] as $required) {
        Assert::assertArrayHasKey($required, $snapshot, "Schema snapshot is missing required table {$required}");
    }

    return $snapshot;
}

/** Pads a valid `k1:` callback payload to exactly 65 bytes (V9). */
function padCallbackTo65(string $valid): string
{
    $parts = explode(':', $valid);
    $need = 65 - strlen($valid);

    while ($need > 1 && count($parts) < 6) {
        $take = min(26, $need - 1);

        if ($need - ($take + 1) === 1 && count($parts) < 5) {
            $take--;
        }

        $parts[] = str_repeat('a', $take);
        $need -= $take + 1;
    }

    if ($need > 0) {
        $last = array_key_last($parts);
        $parts[$last] .= str_repeat('a', $need);
    }

    $padded = implode(':', $parts);
    Assert::assertSame(65, strlen($padded));

    return $padded;
}

/**
 * Extracts the single `answerCallbackQuery` payload from `$calls` and asserts every call targets actor A's chat.
 *
 * @param  list<array{0: string, 1: array<string, mixed>}>  $calls
 * @return array<string, mixed>
 */
function forgerySingleAnswer(array $calls, string $label): array
{
    $answers = array_values(array_filter($calls, static fn (array $call): bool => $call[0] === 'answerCallbackQuery'));
    Assert::assertCount(1, $answers, "{$label}: expected one answerCallbackQuery");

    foreach ($calls as [$method, $params]) {
        if ($method !== 'answerCallbackQuery') {
            Assert::assertArrayHasKey('chat_id', $params, "{$label}: {$method} missing chat_id");
            Assert::assertSame(UpdateFactory::FIRST_USER_ID, (int) $params['chat_id'], "{$label}: called {$method} on another chat");
        } elseif (isset($params['chat_id'])) {
            Assert::assertSame(UpdateFactory::FIRST_USER_ID, (int) $params['chat_id'], "{$label}: called {$method} on another chat");
        }
    }

    return $answers[0][1];
}

/**
 * Asserts the W1 call allow-list for a standard rejected foreign press:
 * only `answerCallbackQuery` plus at most one `editMessageReplyMarkup` clearing the keyboard.
 *
 * @param  list<array{0: string, 1: array<string, mixed>}>  $calls
 */
function forgeryAssertStandardForeignCalls(array $calls, string $label): void
{
    $nonAnswer = array_values(array_filter($calls, static fn (array $call): bool => $call[0] !== 'answerCallbackQuery'));
    Assert::assertLessThanOrEqual(1, count($nonAnswer), "{$label}: made more than one non-answer call");

    if ($nonAnswer !== []) {
        Assert::assertSame('editMessageReplyMarkup', $nonAnswer[0][0], "{$label}: made disallowed call {$nonAnswer[0][0]}");
        Assert::assertSame(['inline_keyboard' => []], $nonAnswer[0][1]['reply_markup'] ?? null, "{$label}: did not clear keyboard");
    }
}

/**
 * Asserts that `$after` matches `$before` across the entire schema except for one newly logged `ln:s` copy
 * belonging to `$actorId` with `radar_id === null` (W2).
 *
 * @param  array<string, list<array<string, mixed>>>  $before
 * @param  array<string, list<array<string, mixed>>>  $after
 */
function forgeryAssertOnlyAddedListingMessage(array $before, array $after, int $actorId, int $listingNumber, string $label): void
{
    $beforeRows = $before['bot_listing_messages'] ?? [];
    $afterRows = $after['bot_listing_messages'] ?? [];
    $beforeIds = array_column($beforeRows, 'id');
    $added = array_values(array_filter($afterRows, static fn (array $row): bool => ! in_array($row['id'] ?? null, $beforeIds, true)));

    Assert::assertCount(1, $added, "{$label}: expected exactly one new bot_listing_messages row");
    Assert::assertSame($actorId, (int) ($added[0]['user_id'] ?? 0), "{$label}: new listing message belongs to wrong user");
    Assert::assertSame($listingNumber, (int) ($added[0]['listing_number'] ?? 0), "{$label}: unexpected listing number");
    Assert::assertSame(CardOrigin::Starter->value, $added[0]['origin'] ?? null, "{$label}: unexpected origin");
    Assert::assertNull($added[0]['radar_id'] ?? null, "{$label}: foreign radar id leaked into bot_listing_messages.radar_id");

    $addedId = $added[0]['id'];
    $after['bot_listing_messages'] = array_values(array_filter($afterRows, static fn (array $row): bool => ($row['id'] ?? null) !== $addedId));
    Assert::assertSame($before, $after, "{$label}: changed unexpected database rows");
}

/** @param  array<string, mixed>  $answer */
function forgeryIsSilentAnswer(array $answer): bool
{
    return ! isset($answer['text']) && ($answer['show_alert'] ?? false) === false;
}

/** @param  array<string, mixed>  $answer */
function forgeryIsStaleAlert(array $answer): bool
{
    return ($answer['show_alert'] ?? false) === true
        && ($answer['text'] ?? null) === BotText::plain('stale.alert', [], 'ru');
}

/** Stub listing's raw phone digits from `catalog.json`. */
function forgeryStubPhoneDigits(int $number): string
{
    $catalog = json_decode((string) file_get_contents(resource_path('fixtures/v1/listings/catalog.json')), true, flags: JSON_THROW_ON_ERROR);

    foreach ($catalog as $entry) {
        if ($entry['number'] === $number) {
            return (string) preg_replace('/\D/', '', (string) $entry['stub']['phone']);
        }
    }

    throw new LogicException("No stub listing {$number}.");
}

it('covers every op declared by CardCallback, RequestMessageRenderer and SubsCommand constants and every id-carrying callback action', function (): void {
    $cases = array_values(forgeryForeignOpCases());
    $byAction = [];

    foreach ($cases as [$action, $op]) {
        $byAction[$action][] = $op;
    }

    $cardOps = array_keys((new ReflectionClassConstant(CardCallback::class, 'OPERATIONS'))->getValue());
    $rqOps = array_keys(RequestMessageRenderer::ACTIONS);
    $sbOps = array_merge(
        (new ReflectionClassConstant(SubsCommand::class, 'OPS'))->getValue(),
        (new ReflectionClassConstant(SubsCommand::class, 'DEV033'))->getValue(),
        ['rr'],
    );

    $noIdActions = ['lg', 'nw', 'nop', 'fp', 'fl', 'st', 'ow'];
    $registeredActions = TelegramServiceProvider::handlers(new HandlerRegistry)->callbackActions();
    $expectedActions = array_values(array_diff($registeredActions, $noIdActions));
    sort($expectedActions);
    $coveredActions = array_keys($byAction);
    sort($coveredActions);

    expect(array_diff($cardOps, $byAction['cd'] ?? []))->toBe([], 'CardCallback::OPERATIONS has ops missing from BotForgeryTest')
        ->and(array_diff($rqOps, $byAction['rq'] ?? []))->toBe([], 'RequestMessageRenderer::ACTIONS has ops missing from BotForgeryTest')
        ->and(array_diff($sbOps, $byAction['sb'] ?? []))->toBe([], 'SubsCommand ops missing from BotForgeryTest')
        ->and(array_diff($noIdActions, $registeredActions))->toBe([], 'No-id action list contains unregistered callback actions')
        ->and($coveredActions)->toBe($expectedActions, 'Foreign dataset actions must equal callbackActions() minus no-id actions');
});

it('rejects malformed presses (65 bytes, k2 prefix, outside options) without changing any table or sending extra calls', function (string $action): void {
    $this->freezeTime();
    Http::preventStrayRequests();
    WizardHarness::install();
    CardFixtures::media();
    config(['owner.moderator_ids' => [UpdateFactory::FIRST_USER_ID]]);

    $actor = RadarScreens::user();
    $victim = RadarScreens::user('B');
    $ownRadar = RadarScreens::radar($actor);
    $victimRadar = RadarScreens::radar($victim);
    RadarScreens::rule($victimRadar, HideRuleKind::Channel, 'synthetic_channel');
    $ownListing = OwnerListing::factory()->for($actor)->active()->create();
    $ownRequest = ContactRequest::factory()->on($ownListing)->create();
    $victimListing = OwnerListing::factory()->for($victim)->active()->create();
    ContactRequest::factory()->on($victimListing)->create();

    $chat = conversation()->send('/new');
    WizardHarness::skip($chat);
    $chat->as('B')->send('/new');
    WizardHarness::skip($chat);
    $chat->as('A');

    $actorStore = ConversationStore::for($actor->id);
    $victimStore = ConversationStore::for($victim->id);
    $ownSid = $actorStore->current()->sid;
    $number = CallbackCodec::toBase36(100001);

    [$valid, $outside] = match ($action) {
        'lg' => [['en'], ['invalid']],
        'nw', 'nop' => [[], ['invalid']],
        'wz' => [[$ownSid, 's1', 'rl'], [$ownSid, 's1', 'invalid']],
        'sb' => [[$ownRadar->id, 'ps'], [$ownRadar->id, 'invalid']],
        'fp' => [['p', 'st'], ['p', 'invalid']],
        'tp' => [[$ownRadar->id, 'dg'], [$ownRadar->id, 'invalid']],
        'cd' => [[$number, 'map'], [$number, 'fv', 'invalid']],
        'rq' => [[$ownRequest->id, 'gv'], [$ownRequest->id, 'invalid']],
        'mo' => [[$victimListing->id, 'hdy'], [$victimListing->id, 'invalid']],
        'ln' => [[$number, 'n'], [$number, 'invalid']],
        'fl' => [['1'], ['0']],
        'st' => [['q', '0'], ['q', '99']],
        'ow' => [['rm'], ['invalid']],
        'pv' => [['dl'], ['invalid']],
    };

    $validPayload = CallbackCodec::encode($action, ...$valid);
    $presses = [
        '65 bytes' => padCallbackTo65($validPayload),
        'unknown version' => 'k2'.substr($validPayload, 2),
        'outside options' => CallbackCodec::encode($action, ...$outside),
    ];

    $before = forgerySchemaSnapshot($actor->id);
    $actorDraft = $actorStore->current()?->toArray();
    $victimDraft = $victimStore->current()?->toArray();
    $api = $chat->api();

    foreach ($presses as $case => $data) {
        $offset = count($api->calls());
        $chat->pressData($data);
        $calls = array_slice($api->calls(), $offset);

        $answer = forgerySingleAnswer($calls, "{$action}: {$case}");
        Assert::assertTrue(forgeryIsStaleAlert($answer), "{$action}: {$case} did not answer with stale alert: ".json_encode($answer));

        $edits = array_values(array_filter($calls, static fn (array $call): bool => $call[0] === 'editMessageReplyMarkup'));
        Assert::assertLessThanOrEqual(1, count($edits), "{$action}: {$case} made more than one editMessageReplyMarkup");

        if ($edits !== []) {
            Assert::assertSame(['inline_keyboard' => []], $edits[0][1]['reply_markup'] ?? null, "{$action}: {$case} did not clear keyboard");
        }

        $other = array_values(array_filter($calls, static fn (array $call): bool => ! in_array($call[0], ['answerCallbackQuery', 'editMessageReplyMarkup'], true)));
        Assert::assertSame([], array_column($other, 0), "{$action}: {$case} made disallowed calls");

        Assert::assertSame($before, forgerySchemaSnapshot($actor->id), "{$action}: {$case} changed database rows");
        Assert::assertSame($actorDraft, $actorStore->current()?->toArray(), "{$action}: {$case} changed actor draft");
        Assert::assertSame($victimDraft, $victimStore->current()?->toArray(), "{$action}: {$case} changed victim draft");
        WizardHarness::skip($chat);
    }
})->with(TelegramServiceProvider::handlers(new HandlerRegistry)->callbackActions());

it('rejects foreign identifiers on every op after a positive control with the actor\'s own id', function (string $action, string $op): void {
    $this->freezeTime();
    Http::preventStrayRequests();
    WizardHarness::installReview();
    CardFixtures::media();
    config([
        'contacts.soft_limit' => null,
        'contacts.hard_limit' => null,
        'bot.dev033' => in_array($op, ['hr', 'ray', 'rr'], true),
        'radar.author_hide_rules' => $action === 'cd' && $op === 'ha',
    ]);

    $actor = RadarScreens::user();
    $victim = RadarScreens::user('B');
    ListingRef::factory()->create([
        'listing_number' => 100001,
        'source_channel' => 'stub_channel_a',
        'district_code' => 'yunusobod',
        'author_key' => 'phone:synthetic_author_100001',
    ]);

    $ownRadarOverrides = match (true) {
        $action === 'sb' && $op === 'on' => ['active' => false],
        $action === 'sb' && $op === 'in' => ['mode' => RadarMode::Digest],
        $action === 'tp' && $op === 'in' => ['mode' => RadarMode::Digest],
        default => [],
    };
    $ownRadar = RadarScreens::radar($actor, ['price_max' => 700], $ownRadarOverrides);
    $victimRadar = RadarScreens::radar($victim, ['price_max' => 900], $ownRadarOverrides);
    RadarScreens::rule($ownRadar, HideRuleKind::Channel, 'actor_channel');
    RadarScreens::rule($victimRadar, HideRuleKind::Channel, 'victim_channel');
    $ownRuleId = (int) $ownRadar->hideRules()->value('id');
    $victimRuleId = (int) $victimRadar->hideRules()->value('id');

    $ownListing = OwnerListing::factory()->for($actor)->active()->create();
    $victimListing = OwnerListing::factory()->for($victim)->active()->create();

    $requestState = match ($op) {
        'rf', 'ra' => ['status' => ContactRequestStatus::Declined, 'answered_at' => now(), 'reason' => null],
        'ud' => ['status' => ContactRequestStatus::Given, 'previous_status' => ContactRequestStatus::Pending, 'answered_at' => now(), 'undo_until' => now()->addMinutes(5)],
        'lt' => ['status' => ContactRequestStatus::Given, 'answered_at' => now(), 'late_until' => now()->addDays(5)],
        default => ['status' => ContactRequestStatus::Pending],
    };
    $ownRequest = ContactRequest::factory()->on($ownListing)->create($requestState);
    $victimRequest = ContactRequest::factory()->on($victimListing)->create($requestState);

    $ownGiven = ContactRequest::factory()->on($victimListing)->status(ContactRequestStatus::Given)->create([
        'seeker_id' => $actor->id,
        'listing_number' => 100001,
    ]);
    $victimGiven = ContactRequest::factory()->on($ownListing)->status(ContactRequestStatus::Given)->create([
        'seeker_id' => $victim->id,
        'listing_number' => 100001,
    ]);

    $known = CallbackCodec::toBase36(100001);
    $missing = CallbackCodec::toBase36(StubListingSource::NOT_FOUND);
    $chat = conversation();
    $api = $chat->api();
    $victimStore = ConversationStore::for($victim->id);

    // Prepare conversation state for `wz` and `pv`, and run the V8 positive control with actor's own id.
    if ($action === 'wz') {
        $prepareWizard = static function (string $who) use ($chat, $op): string {
            $chat->as($who);
            match ($op) {
                's1', 'cx' => WizardHarness::drive($chat),
                'bk' => WizardHarness::drive($chat, 'bot.wizard.deal.rent_long'),
                'ed', 'sv' => WizardHarness::drive($chat, 'bot.wizard.deal.sale', 'bot.wizard.object.land', ['bot.wizard.area.done', ['n' => '0']], ['selected' => 'bot.wizard.budget.any'], ['selected' => 'bot.wizard.owner.any']),
            };

            return (string) WizardHarness::store($who)->current()?->sid;
        };

        $ownSid = $prepareWizard('A');
        $victimSid = $prepareWizard('B');
        $chat->as('A');

        $wzArgs = static fn (string $sid): array => match ($op) {
            's1' => [$sid, 's1', 'rl'],
            'ed' => [$sid, 'ed', 'deal'],
            default => [$sid, $op],
        };

        $ownData = CallbackCodec::encode('wz', ...$wzArgs($ownSid));
        $foreignData = CallbackCodec::encode('wz', ...$wzArgs($victimSid));
    } elseif ($action === 'pv') {
        Bus::fake([EraseUserFromBot::class]);
        $chat->as('A')->send('/privacy');
        WizardHarness::skip($chat);
        $chat->press('bot.privacy.delete_button');
        WizardHarness::skip($chat);
        $ownData = CallbackCodec::encode('pv', $op);
        $foreignData = CallbackCodec::encode('pv', $op);
    } elseif ($action === 'mo') {
        $chat->send('/help');
        WizardHarness::skip($chat);
        config(['owner.moderator_ids' => [UpdateFactory::FIRST_USER_ID]]);
        $ownData = CallbackCodec::encode('mo', $ownListing->id, $op);
        $foreignData = CallbackCodec::encode('mo', $victimListing->id, $op);
    } else {
        $chat->send('/help');
        WizardHarness::skip($chat);

        [$ownData, $foreignData] = match ($action) {
            'sb' => match ($op) {
                'rr' => [
                    CallbackCodec::encode('sb', $ownRadar->id, 'rr', CallbackCodec::toBase36($ownRuleId)),
                    CallbackCodec::encode('sb', $victimRadar->id, 'rr', CallbackCodec::toBase36($victimRuleId)),
                ],
                default => [
                    CallbackCodec::encode('sb', $ownRadar->id, $op),
                    CallbackCodec::encode('sb', $victimRadar->id, $op),
                ],
            },
            'cd' => match ($op) {
                'fv', 'rt', 'ag' => [
                    CallbackCodec::encode('cd', $known, $op, '1'),
                    CallbackCodec::encode('cd', $missing, $op, '1'),
                ],
                'hc', 'hd', 'ha' => [
                    CallbackCodec::encode('cd', $known, $op, $ownRadar->id),
                    CallbackCodec::encode('cd', $known, $op, $victimRadar->id),
                ],
                'ct' => [
                    CallbackCodec::encode('cd', $known, 'ct', $ownGiven->id),
                    CallbackCodec::encode('cd', $known, 'ct', $victimGiven->id),
                ],
                default => [
                    CallbackCodec::encode('cd', $known, $op),
                    CallbackCodec::encode('cd', $missing, $op),
                ],
            },
            'rq' => [
                CallbackCodec::encode('rq', $ownRequest->id, $op),
                CallbackCodec::encode('rq', $victimRequest->id, $op),
            ],
            'tp' => [
                CallbackCodec::encode('tp', $ownRadar->id, $op),
                CallbackCodec::encode('tp', $victimRadar->id, $op),
            ],
            'ln' => match ($op) {
                's' => [
                    CallbackCodec::encode('ln', $known, 's', $ownRadar->id),
                    CallbackCodec::encode('ln', $known, 's', $victimRadar->id),
                ],
                default => [
                    CallbackCodec::encode('ln', $known, $op),
                    CallbackCodec::encode('ln', $missing, $op),
                ],
            },
        };
    }

    $actorStore = ConversationStore::for($actor->id);
    $ownRadarTitle = RadarTitle::of($ownRadar, 'ru');
    $victimRadarTitle = RadarTitle::of($victimRadar, 'ru');
    $radarsCountBefore = $actor->radars()->count();
    $disclosedBeforeControl = ActionLogEntry::query()->where('user_id', $actor->id)->where('name', 'contact_disclosed')->count();

    // Positive control (V8 + W4): same press with the actor's own id proves its expected reply or effect.
    $controlOffset = count($api->calls());
    $chat->pressData($ownData);
    $controlCalls = array_slice($api->calls(), $controlOffset);
    $controlAnswer = forgerySingleAnswer($controlCalls, "{$action}:{$op} control");
    Assert::assertFalse(forgeryIsStaleAlert($controlAnswer), "{$action}:{$op} positive control unexpectedly got stale alert");

    $controlMethods = array_column($controlCalls, 0);
    $controlEdits = array_values(array_filter($controlCalls, static fn (array $call): bool => $call[0] === 'editMessageText'));
    $controlMarkupEdits = array_values(array_filter($controlCalls, static fn (array $call): bool => $call[0] === 'editMessageReplyMarkup'));
    $controlSends = array_values(array_filter($controlCalls, static fn (array $call): bool => in_array($call[0], ['sendPhoto', 'sendMessage'], true)));

    match ("{$action}:{$op}") {
        'sb:op', 'sb:dln' => (function () use ($controlAnswer, $controlEdits, $ownRadarTitle): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertCount(1, $controlEdits);
            Assert::assertStringContainsString(Html::escape($ownRadarTitle), (string) ($controlEdits[0][1]['text'] ?? ''));
        })(),
        'sb:ps' => (function () use ($controlAnswer, $ownRadar): void {
            Assert::assertSame(BotText::plain('subs.paused', [], 'ru'), $controlAnswer['text'] ?? null);
            Assert::assertFalse((bool) $ownRadar->fresh()?->active);
        })(),
        'sb:on' => (function () use ($controlAnswer, $controlEdits, $ownRadar): void {
            Assert::assertTrue((bool) $ownRadar->fresh()?->active);
            Assert::assertNotEmpty($controlAnswer['text'] ?? null);
            Assert::assertCount(1, $controlEdits);
        })(),
        'sb:dg' => (function () use ($controlAnswer, $ownRadar): void {
            Assert::assertSame(BotText::plain('subs.mode_digest', [], 'ru'), $controlAnswer['text'] ?? null);
            Assert::assertSame(RadarMode::Digest, $ownRadar->fresh()?->mode);
        })(),
        'sb:in' => (function () use ($controlAnswer, $ownRadar): void {
            Assert::assertSame(BotText::plain('subs.mode_instant', [], 'ru'), $controlAnswer['text'] ?? null);
            Assert::assertSame(RadarMode::Instant, $ownRadar->fresh()?->mode);
        })(),
        'sb:ra', 'sb:ray' => (function () use ($controlAnswer, $ownRadar): void {
            Assert::assertSame(BotText::plain('subs.hidden_shown', [], 'ru'), $controlAnswer['text'] ?? null);
            Assert::assertSame(0, $ownRadar->hideRules()->count());
        })(),
        'sb:ed' => (function () use ($controlAnswer, $controlEdits, $actorStore, $ownRadar): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertCount(1, $controlEdits);
            Assert::assertSame(ConversationKind::WizardEdit, $actorStore->current()?->kind);
            Assert::assertSame($ownRadar->id, $actorStore->current()?->editRadar);
        })(),
        'sb:dl' => (function () use ($controlAnswer, $controlEdits, $ownRadarTitle): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertCount(1, $controlEdits);
            Assert::assertStringContainsString(BotText::get('subs.delete_confirm', ['title' => $ownRadarTitle], 'ru'), (string) ($controlEdits[0][1]['text'] ?? ''));
        })(),
        'sb:dly' => (function () use ($controlAnswer, $ownRadar): void {
            Assert::assertSame(BotText::plain('subs.deleted', [], 'ru'), $controlAnswer['text'] ?? null);
            Assert::assertNull(Radar::query()->find($ownRadar->id));
        })(),
        'sb:hr' => (function () use ($controlAnswer, $controlEdits): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertCount(1, $controlEdits);
            Assert::assertStringContainsString(BotText::get('subs.hidden_rules', [], 'ru'), (string) ($controlEdits[0][1]['text'] ?? ''));
        })(),
        'sb:rr' => (function () use ($controlAnswer, $ownRuleId): void {
            Assert::assertSame(BotText::plain('subs.rule_removed', [], 'ru'), $controlAnswer['text'] ?? null);
            Assert::assertNull(RadarHideRule::query()->find($ownRuleId));
        })(),
        'cd:map' => (function () use ($controlAnswer, $controlMethods): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertContains('sendVenue', $controlMethods);
        })(),
        'cd:ph' => (function () use ($controlAnswer, $controlMethods): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertTrue(in_array('sendPhoto', $controlMethods, true) || in_array('sendMediaGroup', $controlMethods, true));
        })(),
        'cd:ct' => (function () use ($controlAnswer, $controlSends, $actor, $disclosedBeforeControl): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertCount(1, $controlSends);
            Assert::assertStringContainsString(forgeryStubPhoneDigits(100001), (string) preg_replace('/\D/', '', (string) ($controlSends[0][1]['text'] ?? '')));
            Assert::assertSame($disclosedBeforeControl + 1, ActionLogEntry::query()->where('user_id', $actor->id)->where('name', 'contact_disclosed')->count());
        })(),
        'cd:fv' => (function () use ($controlAnswer, $actor): void {
            Assert::assertSame(BotText::plain('card.fav.added', [], 'ru'), $controlAnswer['text'] ?? null);
            Assert::assertTrue($actor->favorites()->where('listing_number', 100001)->exists());
        })(),
        'cd:rt' => (function () use ($controlAnswer, $actor): void {
            Assert::assertSame(BotText::plain('card.rented.marked', [], 'ru'), $controlAnswer['text'] ?? null);
            Assert::assertTrue($actor->listingVotes()->where('listing_number', 100001)->exists());
        })(),
        'cd:ag' => (function () use ($controlAnswer, $actor): void {
            Assert::assertSame(BotText::plain('card.agent.voted', [], 'ru'), $controlAnswer['text'] ?? null);
            Assert::assertTrue($actor->listingVotes()->where('listing_number', 100001)->exists());
        })(),
        'cd:hs' => (function () use ($controlAnswer, $controlMarkupEdits): void {
            Assert::assertSame(BotText::plain('card.hide.prompt', [], 'ru'), $controlAnswer['text'] ?? null);
            Assert::assertCount(1, $controlMarkupEdits);
        })(),
        'cd:hx' => (function () use ($controlAnswer, $controlMarkupEdits): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertCount(1, $controlMarkupEdits);
        })(),
        'cd:hc' => (function () use ($controlAnswer, $ownRadar): void {
            Assert::assertSame(BotText::plain('card.hide.saved', [], 'ru'), $controlAnswer['text'] ?? null);
            Assert::assertTrue($ownRadar->hideRules()->where('kind', HideRuleKind::Channel)->where('target', 'stub_channel_a')->exists());
        })(),
        'cd:hd' => (function () use ($controlAnswer, $ownRadar): void {
            Assert::assertSame(BotText::plain('card.hide.saved', [], 'ru'), $controlAnswer['text'] ?? null);
            Assert::assertTrue($ownRadar->hideRules()->where('kind', HideRuleKind::District)->where('target', 'yunusobod')->exists());
        })(),
        'cd:ha' => (function () use ($controlAnswer, $ownRadar): void {
            Assert::assertSame(BotText::plain('card.hide.saved', [], 'ru'), $controlAnswer['text'] ?? null);
            Assert::assertTrue($ownRadar->hideRules()->where('kind', HideRuleKind::Author)->where('target', 'phone:synthetic_author_100001')->exists());
        })(),
        'rq:gv' => (function () use ($controlAnswer, $ownRequest): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertSame(ContactRequestStatus::Given, $ownRequest->fresh()?->status);
        })(),
        'rq:dc' => (function () use ($controlAnswer, $ownRequest): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertSame(ContactRequestStatus::Declined, $ownRequest->fresh()?->status);
        })(),
        'rq:rf' => (function () use ($controlAnswer, $ownRequest): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertSame(ContactRequest::REASON_FOUND, $ownRequest->fresh()?->reason);
        })(),
        'rq:ra' => (function () use ($controlAnswer, $ownRequest): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertSame(ContactRequestStatus::Agent, $ownRequest->fresh()?->status);
            Assert::assertSame(ContactRequest::REASON_AGENT, $ownRequest->fresh()?->reason);
        })(),
        'rq:ud' => (function () use ($controlAnswer, $ownRequest): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertSame(ContactRequestStatus::Pending, $ownRequest->fresh()?->status);
        })(),
        'rq:lt' => (function () use ($controlAnswer, $ownRequest): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertSame(ContactRequestStatus::Agent, $ownRequest->fresh()?->status);
            Assert::assertSame(ContactRequest::REASON_LATE, $ownRequest->fresh()?->reason);
        })(),
        'mo:hd' => (function () use ($controlAnswer, $controlMarkupEdits): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertCount(1, $controlMarkupEdits);
            Assert::assertStringContainsString(BotText::plain('moderation.confirm', [], 'ru'), json_encode($controlMarkupEdits[0][1]['reply_markup'] ?? [], JSON_UNESCAPED_UNICODE) ?: '');
        })(),
        'mo:hdy' => (function () use ($controlAnswer, $ownListing): void {
            Assert::assertSame(BotText::plain('moderation.held', [], 'ru'), $controlAnswer['text'] ?? null);
            Assert::assertNotNull($ownListing->fresh()?->held_at);
        })(),
        'mo:hdn' => (function () use ($controlAnswer, $controlMarkupEdits, $ownListing): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertCount(1, $controlMarkupEdits);
            Assert::assertSame(ModerationNoticeRenderer::keyboard($ownListing, 'ru')->toArray(), $controlMarkupEdits[0][1]['reply_markup'] ?? null);
        })(),
        'pv:dly' => (function () use ($controlAnswer, $controlEdits, $actorStore, $actor): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertCount(1, $controlEdits);
            Assert::assertSame(BotText::get('privacy.deleting', [], 'ru'), $controlEdits[0][1]['text'] ?? null);
            Assert::assertNull($actorStore->current());
            Bus::assertDispatchedTimes(EraseUserFromBot::class, 1);
            Bus::assertDispatched(EraseUserFromBot::class, static fn (EraseUserFromBot $job): bool => $job->userId === $actor->id);
        })(),
        'pv:dln' => (function () use ($controlAnswer, $controlEdits, $actorStore): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertCount(1, $controlEdits);
            Assert::assertStringContainsString(BotText::plain('privacy.delete_button', [], 'ru'), json_encode($controlEdits[0][1]['reply_markup'] ?? [], JSON_UNESCAPED_UNICODE) ?: '');
            Assert::assertNull($actorStore->current());
            Bus::assertNotDispatched(EraseUserFromBot::class);
        })(),
        'wz:s1' => (function () use ($controlAnswer, $controlEdits, $actorStore): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertCount(1, $controlEdits);
            Assert::assertSame('object', $actorStore->current()?->step);
        })(),
        'wz:bk', 'wz:ed' => (function () use ($controlAnswer, $controlEdits, $actorStore): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertCount(1, $controlEdits);
            Assert::assertSame('deal', $actorStore->current()?->step);
        })(),
        'wz:cx' => (function () use ($controlAnswer, $controlEdits, $actorStore): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertCount(1, $controlEdits);
            Assert::assertStringContainsString(BotText::get('wizard.cancelled', [], 'ru'), (string) ($controlEdits[0][1]['text'] ?? ''));
            Assert::assertNull($actorStore->current());
        })(),
        'wz:sv' => (function () use ($controlAnswer, $actor, $radarsCountBefore): void {
            Assert::assertSame(BotText::plain('toasts.saved', [], 'ru'), $controlAnswer['text'] ?? null);
            Assert::assertSame($radarsCountBefore + 1, $actor->radars()->count());
        })(),
        'tp:in' => (function () use ($controlAnswer, $controlEdits, $ownRadar): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertCount(1, $controlEdits);
            Assert::assertSame(RadarMode::Instant, $ownRadar->fresh()?->mode);
        })(),
        'tp:dg' => (function () use ($controlAnswer, $controlEdits, $ownRadar): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertCount(1, $controlEdits);
            Assert::assertSame(RadarMode::Digest, $ownRadar->fresh()?->mode);
        })(),
        'ln:f' => (function () use ($controlAnswer, $controlSends, $actor): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertCount(1, $controlSends);
            $row = BotListingMessage::query()->where('user_id', $actor->id)->latest('id')->first();
            Assert::assertSame(CardOrigin::Fav, $row?->origin);
            Assert::assertSame(100001, $row?->listing_number);
        })(),
        'ln:s' => (function () use ($controlAnswer, $controlSends, $actor, $ownRadar): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertCount(1, $controlSends);
            $row = BotListingMessage::query()->where('user_id', $actor->id)->latest('id')->first();
            Assert::assertSame(CardOrigin::Starter, $row?->origin);
            Assert::assertSame(100001, $row?->listing_number);
            Assert::assertSame($ownRadar->id, $row?->radar_id);
        })(),
        'ln:n' => (function () use ($controlAnswer, $controlSends, $actor): void {
            Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer));
            Assert::assertCount(1, $controlSends);
            $row = BotListingMessage::query()->where('user_id', $actor->id)->latest('id')->first();
            Assert::assertSame(CardOrigin::Number, $row?->origin);
            Assert::assertSame(100001, $row?->listing_number);
        })(),
    };
    WizardHarness::skip($chat);

    // Tear down privileged state before the foreign press.
    if ($action === 'mo') {
        config(['owner.moderator_ids' => [UpdateFactory::FIRST_USER_ID + 1]]);
    } elseif ($action === 'pv') {
        $actorStore->forget();
        $chat->as('B')->send('/privacy');
        WizardHarness::skip($chat);
        $chat->press('bot.privacy.delete_button');
        WizardHarness::skip($chat);
        $chat->as('A');
    }

    // Foreign press (V7 + V11 + W1 + W2 + W5): snapshot whole schema and both drafts before and after.
    $before = forgerySchemaSnapshot($actor->id);
    $actorDraft = $actorStore->current()?->toArray();
    $victimDraft = $victimStore->current()?->toArray();

    $offset = count($api->calls());
    $chat->pressData($foreignData);
    $calls = array_slice($api->calls(), $offset);
    $answer = forgerySingleAnswer($calls, "{$action}:{$op} foreign");
    $nonAnswer = array_values(array_filter($calls, static fn (array $call): bool => $call[0] !== 'answerCallbackQuery'));

    if ($action === 'sb' && $op === 'dly') {
        // WP-55 double-tap idempotency: unknown/foreign delete confirm answers the deleted toast and edits to actor's own list without victim data.
        Assert::assertSame(BotText::plain('subs.deleted', [], 'ru'), $answer['text'] ?? null, 'sb:dly foreign answer');
        Assert::assertArrayNotHasKey('show_alert', $answer, 'sb:dly foreign should not alert');
        Assert::assertCount(1, $nonAnswer, 'sb:dly foreign must make exactly one edit call');
        Assert::assertSame('editMessageText', $nonAnswer[0][0], 'sb:dly foreign made disallowed call');
        $editText = (string) ($nonAnswer[0][1]['text'] ?? '');
        $editPayload = json_encode($nonAnswer[0][1], JSON_UNESCAPED_UNICODE) ?: '';
        Assert::assertStringNotContainsString($victimRadarTitle, $editText, 'sb:dly foreign leaked victim radar title in text');
        Assert::assertStringNotContainsString($victimRadar->id, $editText, 'sb:dly foreign leaked victim radar id in text');
        Assert::assertStringNotContainsString($victimRadarTitle, $editPayload, 'sb:dly foreign leaked victim radar title in edit payload');
        Assert::assertStringNotContainsString($victimRadar->id, $editPayload, 'sb:dly foreign leaked victim radar id in edit payload');
        Assert::assertSame($before, forgerySchemaSnapshot($actor->id), "{$action}:{$op} foreign changed database rows");
    } elseif ($action === 'cd' && in_array($op, ['hc', 'hd', 'ha'], true)) {
        // HideSimilar::outdated returns stale alert + the card keyboard back (W1).
        Assert::assertTrue(forgeryIsStaleAlert($answer), "{$action}:{$op} foreign did not answer with stale alert: ".json_encode($answer));
        Assert::assertCount(1, $nonAnswer, "{$action}:{$op} foreign must make exactly one editMessageReplyMarkup call");
        Assert::assertSame('editMessageReplyMarkup', $nonAnswer[0][0], "{$action}:{$op} foreign made disallowed call");
        $expectedCard = app(ListingCardDataFactory::class)->for($actor, 100001, 'ru')->card;
        $expectedMarkup = app(ListingCardRenderer::class)->renderAs($expectedCard, false)->keyboard?->toArray();
        Assert::assertSame($expectedMarkup, $nonAnswer[0][1]['reply_markup'] ?? null, "{$action}:{$op} foreign did not restore HideSimilar card keyboard");
        Assert::assertSame($before, forgerySchemaSnapshot($actor->id), "{$action}:{$op} foreign changed database rows");
    } elseif ($action === 'ln' && $op === 's') {
        // W2: ln:s on a known listing with a foreign radar opens the public listing without linking the victim's radar.
        Assert::assertTrue(forgeryIsSilentAnswer($answer), 'ln:s foreign must answer silently');
        Assert::assertCount(1, $nonAnswer, 'ln:s foreign must make exactly one card send call');
        Assert::assertContains($nonAnswer[0][0], ['sendPhoto', 'sendMessage'], 'ln:s foreign made disallowed call');
        $sentPayload = json_encode($nonAnswer[0][1], JSON_UNESCAPED_UNICODE) ?: '';
        Assert::assertStringNotContainsString($victimRadarTitle, $sentPayload, 'ln:s foreign leaked victim radar title');
        Assert::assertStringNotContainsString($victimRadar->id, $sentPayload, 'ln:s foreign leaked victim radar id');
        forgeryAssertOnlyAddedListingMessage($before, forgerySchemaSnapshot($actor->id), $actor->id, 100001, 'ln:s foreign');
    } else {
        Assert::assertTrue(forgeryIsStaleAlert($answer), "{$action}:{$op} foreign did not answer with stale alert: ".json_encode($answer));
        forgeryAssertStandardForeignCalls($calls, "{$action}:{$op} foreign");
        Assert::assertSame($before, forgerySchemaSnapshot($actor->id), "{$action}:{$op} foreign changed database rows");
    }

    Assert::assertSame($actorDraft, $actorStore->current()?->toArray(), "{$action}:{$op} foreign changed actor draft");
    Assert::assertSame($victimDraft, $victimStore->current()?->toArray(), "{$action}:{$op} foreign changed victim draft");

    if ($action === 'pv') {
        if ($op === 'dly') {
            Bus::assertDispatchedTimes(EraseUserFromBot::class, 1);
        } else {
            Bus::assertNotDispatched(EraseUserFromBot::class);
        }
    }

    WizardHarness::skip($chat);
})->with(forgeryForeignOpCases());

it('discloses no phone digits and writes no contact_disclosed row for another user\'s Given contact request (V10)', function (): void {
    $this->freezeTime();
    Http::preventStrayRequests();
    CardFixtures::media();
    config(['contacts.soft_limit' => null, 'contacts.hard_limit' => null]);

    $actor = RadarScreens::user();
    $victim = RadarScreens::user('B');
    $owner = RadarScreens::user('C');
    $listing = OwnerListing::factory()->for($owner)->active()->create();

    $ownRequest = ContactRequest::factory()->on($listing)->status(ContactRequestStatus::Given)->create([
        'seeker_id' => $actor->id,
        'listing_number' => 100001,
    ]);
    $victimRequest = ContactRequest::factory()->on($listing)->status(ContactRequestStatus::Given)->create([
        'seeker_id' => $victim->id,
        'listing_number' => 100001,
    ]);

    $number = CallbackCodec::toBase36(100001);
    $digits = forgeryStubPhoneDigits(100001);
    $chat = conversation()->known();
    $api = $chat->api();

    // Positive control (V8): actor's own Given request discloses the phone.
    $controlOffset = count($api->calls());
    $chat->pressData(CallbackCodec::encode('cd', $number, 'ct', $ownRequest->id));
    $controlCalls = array_slice($api->calls(), $controlOffset);
    $controlAnswer = forgerySingleAnswer($controlCalls, 'V10 control');
    Assert::assertFalse(forgeryIsStaleAlert($controlAnswer), 'V10 positive control unexpectedly got stale alert');
    $controlSent = array_values(array_filter($controlCalls, static fn (array $call): bool => $call[0] === 'sendMessage'));
    Assert::assertCount(1, $controlSent, 'V10 positive control should send the phone');
    Assert::assertStringContainsString($digits, (string) preg_replace('/\D/', '', (string) ($controlSent[0][1]['text'] ?? '')));
    WizardHarness::skip($chat);

    // Foreign press (V10 + W1 + W5): victim's Given request must not disclose phone digits, make extra calls, or write contact_disclosed.
    $before = forgerySchemaSnapshot($actor->id);
    $actorStore = ConversationStore::for($actor->id);
    $victimStore = ConversationStore::for($victim->id);
    $actorDraft = $actorStore->current()?->toArray();
    $victimDraft = $victimStore->current()?->toArray();
    $disclosedBefore = ActionLogEntry::query()->where('user_id', $actor->id)->where('name', 'contact_disclosed')->count();

    $offset = count($api->calls());
    $chat->pressData(CallbackCodec::encode('cd', $number, 'ct', $victimRequest->id));
    $calls = array_slice($api->calls(), $offset);
    $answer = forgerySingleAnswer($calls, 'V10 foreign');

    Assert::assertTrue(forgeryIsStaleAlert($answer), 'V10 foreign must answer with stale alert');
    forgeryAssertStandardForeignCalls($calls, 'V10 foreign');

    foreach ($calls as [$method, $params]) {
        $text = (string) ($params['text'] ?? $params['caption'] ?? '');
        $onlyDigits = (string) preg_replace('/\D/', '', $text);
        Assert::assertStringNotContainsString($digits, $onlyDigits, "V10 foreign leaked full stub phone digits in {$method}");
        Assert::assertStringNotContainsString(substr($digits, -7), $onlyDigits, "V10 foreign leaked stub phone suffix in {$method}");
    }

    Assert::assertSame(
        $disclosedBefore,
        ActionLogEntry::query()->where('user_id', $actor->id)->where('name', 'contact_disclosed')->count(),
        'V10 foreign must not write a contact_disclosed row for the actor',
    );
    Assert::assertSame($before, forgerySchemaSnapshot($actor->id), 'V10 foreign changed database rows');
    Assert::assertSame($actorDraft, $actorStore->current()?->toArray(), 'V10 foreign changed actor draft');
    Assert::assertSame($victimDraft, $victimStore->current()?->toArray(), 'V10 foreign changed victim draft');
    WizardHarness::skip($chat);
});

it('ignores a foreign radar id on ln:s without linking or modifying the victim\'s radar (W2)', function (): void {
    $this->freezeTime();
    Http::preventStrayRequests();
    CardFixtures::media();

    $actor = RadarScreens::user();
    $victim = RadarScreens::user('B');
    $ownRadar = RadarScreens::radar($actor, ['price_max' => 700]);
    $victimRadar = RadarScreens::radar($victim, ['price_max' => 900]);
    $victimRadarTitle = RadarTitle::of($victimRadar, 'ru');

    $chat = conversation()->known();
    $api = $chat->api();
    $actorStore = ConversationStore::for($actor->id);
    $victimStore = ConversationStore::for($victim->id);

    // Positive control (W2 + W4): actor's own radar id is linked onto bot_listing_messages.radar_id.
    $controlOffset = count($api->calls());
    $chat->pressData(CallbackCodec::encode('ln', CallbackCodec::toBase36(100001), 's', $ownRadar->id));
    $controlCalls = array_slice($api->calls(), $controlOffset);
    $controlAnswer = forgerySingleAnswer($controlCalls, 'W2 control');
    Assert::assertTrue(forgeryIsSilentAnswer($controlAnswer), 'W2 positive control must answer silently');
    $controlNonAnswer = array_values(array_filter($controlCalls, static fn (array $call): bool => $call[0] !== 'answerCallbackQuery'));
    Assert::assertCount(1, $controlNonAnswer, 'W2 positive control must send one card');
    Assert::assertContains($controlNonAnswer[0][0], ['sendPhoto', 'sendMessage']);
    $controlMessage = BotListingMessage::query()->where('user_id', $actor->id)->latest('id')->first();
    expect($controlMessage)->not->toBeNull()
        ->and($controlMessage?->origin)->toBe(CardOrigin::Starter)
        ->and($controlMessage?->listing_number)->toBe(100001)
        ->and($controlMessage?->radar_id)->toBe($ownRadar->id);
    WizardHarness::skip($chat);

    // Foreign press (W2 + W5): whole-schema snapshot, answer check, and null radar_id.
    $before = forgerySchemaSnapshot($actor->id);
    $actorDraft = $actorStore->current()?->toArray();
    $victimDraft = $victimStore->current()?->toArray();

    $offset = count($api->calls());
    $chat->pressData(CallbackCodec::encode('ln', CallbackCodec::toBase36(100001), 's', $victimRadar->id));
    $calls = array_slice($api->calls(), $offset);
    $answer = forgerySingleAnswer($calls, 'W2 foreign');
    Assert::assertTrue(forgeryIsSilentAnswer($answer), 'W2 foreign must answer silently');
    $nonAnswer = array_values(array_filter($calls, static fn (array $call): bool => $call[0] !== 'answerCallbackQuery'));
    Assert::assertCount(1, $nonAnswer, 'W2 foreign must send one card');
    Assert::assertContains($nonAnswer[0][0], ['sendPhoto', 'sendMessage']);
    $sentPayload = json_encode($nonAnswer[0][1], JSON_UNESCAPED_UNICODE) ?: '';
    Assert::assertStringNotContainsString($victimRadarTitle, $sentPayload, 'W2 foreign leaked victim radar title');
    Assert::assertStringNotContainsString($victimRadar->id, $sentPayload, 'W2 foreign leaked victim radar id');

    forgeryAssertOnlyAddedListingMessage($before, forgerySchemaSnapshot($actor->id), $actor->id, 100001, 'W2 foreign');
    Assert::assertSame($actorDraft, $actorStore->current()?->toArray(), 'W2 foreign changed actor draft');
    Assert::assertSame($victimDraft, $victimStore->current()?->toArray(), 'W2 foreign changed victim draft');
    WizardHarness::skip($chat);
});

it('does not delete another user\'s hide rule through the actor\'s own radar (W3)', function (): void {
    $this->freezeTime();
    Http::preventStrayRequests();
    WizardHarness::install();
    config(['bot.dev033' => true]);

    $actor = RadarScreens::user();
    $victim = RadarScreens::user('B');
    $ownRadar = RadarScreens::radar($actor, ['price_max' => 700]);
    $victimRadar = RadarScreens::radar($victim, ['price_max' => 900], ['hidden_count' => 3]);
    RadarScreens::rule($ownRadar, HideRuleKind::Channel, 'actor_channel');
    RadarScreens::rule($ownRadar, HideRuleKind::District, 'yunusobod');
    RadarScreens::rule($victimRadar, HideRuleKind::Channel, 'victim_channel');

    $ownRuleId = (int) $ownRadar->hideRules()->where('target', 'actor_channel')->value('id');
    $victimRuleId = (int) $victimRadar->hideRules()->value('id');
    $victimRadarTitle = RadarTitle::of($victimRadar, 'ru');

    $chat = conversation();
    $chat->send('/help');
    WizardHarness::skip($chat);
    $api = $chat->api();
    $actorStore = ConversationStore::for($actor->id);
    $victimStore = ConversationStore::for($victim->id);

    // Positive control (W4): actor's own radar + own rule id deletes that rule.
    $controlOffset = count($api->calls());
    $chat->pressData(CallbackCodec::encode('sb', $ownRadar->id, 'rr', CallbackCodec::toBase36($ownRuleId)));
    $controlCalls = array_slice($api->calls(), $controlOffset);
    $controlAnswer = forgerySingleAnswer($controlCalls, 'W3 control');
    Assert::assertSame(BotText::plain('subs.rule_removed', [], 'ru'), $controlAnswer['text'] ?? null);
    Assert::assertNull(RadarHideRule::query()->find($ownRuleId));
    WizardHarness::skip($chat);

    // Foreign rule id on actor's own radar (W3 + W5): idempotent reply, no victim data, whole-schema snapshot unchanged.
    $before = forgerySchemaSnapshot($actor->id);
    $actorDraft = $actorStore->current()?->toArray();
    $victimDraft = $victimStore->current()?->toArray();

    $offset = count($api->calls());
    $chat->pressData(CallbackCodec::encode('sb', $ownRadar->id, 'rr', CallbackCodec::toBase36($victimRuleId)));
    $calls = array_slice($api->calls(), $offset);
    $answer = forgerySingleAnswer($calls, 'W3 foreign');
    Assert::assertSame(BotText::plain('subs.rule_removed', [], 'ru'), $answer['text'] ?? null, 'W3 foreign should answer idempotent toast');
    Assert::assertArrayNotHasKey('show_alert', $answer, 'W3 foreign should not alert');

    $nonAnswer = array_values(array_filter($calls, static fn (array $call): bool => $call[0] !== 'answerCallbackQuery'));
    Assert::assertCount(1, $nonAnswer, 'W3 foreign must make exactly one edit call');
    Assert::assertSame('editMessageText', $nonAnswer[0][0], 'W3 foreign made disallowed call');
    $editPayload = json_encode($nonAnswer[0][1], JSON_UNESCAPED_UNICODE) ?: '';
    Assert::assertStringNotContainsString('victim_channel', $editPayload, 'W3 foreign leaked victim rule target');
    Assert::assertStringNotContainsString($victimRadarTitle, $editPayload, 'W3 foreign leaked victim radar title');
    Assert::assertStringNotContainsString($victimRadar->id, $editPayload, 'W3 foreign leaked victim radar id');

    Assert::assertSame($before, forgerySchemaSnapshot($actor->id), 'W3 foreign changed database rows');
    Assert::assertNotNull(RadarHideRule::query()->find($victimRuleId), 'W3 foreign deleted victim hide rule');
    Assert::assertSame($actorDraft, $actorStore->current()?->toArray(), 'W3 foreign changed actor draft');
    Assert::assertSame($victimDraft, $victimStore->current()?->toArray(), 'W3 foreign changed victim draft');
    WizardHarness::skip($chat);
});
