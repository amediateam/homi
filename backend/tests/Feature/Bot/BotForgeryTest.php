<?php

use App\Enums\ContactRequestStatus;
use App\Enums\Radar\HideRuleKind;
use App\Enums\RadarMode;
use App\Jobs\Privacy\EraseUserFromBot;
use App\Models\ActionLogEntry;
use App\Models\BotListingMessage;
use App\Models\ContactRequest;
use App\Models\ListingRef;
use App\Models\OwnerListing;
use App\Providers\TelegramServiceProvider;
use App\Services\Sources\Stub\StubListingSource;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Handlers\Card\CardCallback;
use App\Telegram\Handlers\SubsCommand;
use App\Telegram\Rendering\BotText;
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
        if (isset($params['chat_id'])) {
            Assert::assertSame(UpdateFactory::FIRST_USER_ID, (int) $params['chat_id'], "{$label}: called {$method} on another chat");
        }
    }

    return $answers[0][1];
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

it('covers every op declared by CardCallback, RequestMessageRenderer and SubsCommand constants', function (): void {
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

    expect(array_diff($cardOps, $byAction['cd'] ?? []))->toBe([], 'CardCallback::OPERATIONS has ops missing from BotForgeryTest')
        ->and(array_diff($rqOps, $byAction['rq'] ?? []))->toBe([], 'RequestMessageRenderer::ACTIONS has ops missing from BotForgeryTest')
        ->and(array_diff($sbOps, $byAction['sb'] ?? []))->toBe([], 'SubsCommand ops missing from BotForgeryTest');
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
                    CallbackCodec::encode('ln', $missing, 's', $victimRadar->id),
                ],
                default => [
                    CallbackCodec::encode('ln', $known, $op),
                    CallbackCodec::encode('ln', $missing, $op),
                ],
            },
        };
    }

    // Positive control (V8): same press with the actor's own id does not get the stale alert.
    $controlOffset = count($api->calls());
    $chat->pressData($ownData);
    $controlCalls = array_slice($api->calls(), $controlOffset);
    $controlAnswer = forgerySingleAnswer($controlCalls, "{$action}:{$op} control");
    Assert::assertFalse(forgeryIsStaleAlert($controlAnswer), "{$action}:{$op} positive control unexpectedly got stale alert");
    WizardHarness::skip($chat);

    // Tear down privileged state before the foreign press.
    if ($action === 'mo') {
        config(['owner.moderator_ids' => [UpdateFactory::FIRST_USER_ID + 1]]);
    } elseif ($action === 'pv') {
        ConversationStore::for($actor->id)->forget();
        $chat->as('B')->send('/privacy');
        WizardHarness::skip($chat);
        $chat->press('bot.privacy.delete_button');
        WizardHarness::skip($chat);
        $chat->as('A');
    }

    // Foreign press (V7 + V11): snapshot whole schema and victim draft before and after.
    $before = forgerySchemaSnapshot($actor->id);
    $victimDraft = $victimStore->current()?->toArray();

    $offset = count($api->calls());
    $chat->pressData($foreignData);
    $calls = array_slice($api->calls(), $offset);
    $answer = forgerySingleAnswer($calls, "{$action}:{$op} foreign");

    if ($action === 'sb' && $op === 'dly') {
        // WP-55 double-tap idempotency: unknown/foreign delete confirm answers the deleted toast and actor's own list without deleting anything.
        Assert::assertSame(BotText::plain('subs.deleted', [], 'ru'), $answer['text'] ?? null, 'sb:dly foreign answer');
        Assert::assertArrayNotHasKey('show_alert', $answer, 'sb:dly foreign should not alert');
    } else {
        Assert::assertTrue(forgeryIsStaleAlert($answer), "{$action}:{$op} foreign did not answer with stale alert: ".json_encode($answer));
    }

    Assert::assertSame($before, forgerySchemaSnapshot($actor->id), "{$action}:{$op} foreign changed database rows");
    Assert::assertSame($victimDraft, $victimStore->current()?->toArray(), "{$action}:{$op} foreign changed victim draft");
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

    // Foreign press (V10): victim's Given request must not disclose phone digits or record contact_disclosed.
    $before = forgerySchemaSnapshot($actor->id);
    $disclosedBefore = ActionLogEntry::query()->where('user_id', $actor->id)->where('name', 'contact_disclosed')->count();

    $offset = count($api->calls());
    $chat->pressData(CallbackCodec::encode('cd', $number, 'ct', $victimRequest->id));
    $calls = array_slice($api->calls(), $offset);
    $answer = forgerySingleAnswer($calls, 'V10 foreign');

    Assert::assertTrue(forgeryIsStaleAlert($answer), 'V10 foreign must answer with stale alert');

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
    WizardHarness::skip($chat);
});

it('ignores a foreign radar id on ln:s without linking or modifying the victim\'s radar', function (): void {
    Http::preventStrayRequests();
    CardFixtures::media();

    $actor = RadarScreens::user();
    $victim = RadarScreens::user('B');
    $victimRadar = RadarScreens::radar($victim);
    $victimRadarsBefore = DB::table('radars')->where('user_id', $victim->id)->get()->map(static fn (object $row): array => (array) $row)->all();

    $chat = conversation()->known();
    $chat->pressData(CallbackCodec::encode('ln', CallbackCodec::toBase36(100001), 's', $victimRadar->id));
    WizardHarness::skip($chat);

    $message = BotListingMessage::query()->where('user_id', $actor->id)->latest('id')->first();
    expect($message)->not->toBeNull()
        ->and($message?->radar_id)->toBeNull()
        ->and(DB::table('radars')->where('user_id', $victim->id)->get()->map(static fn (object $row): array => (array) $row)->all())->toBe($victimRadarsBefore);
});
