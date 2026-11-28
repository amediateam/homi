<?php

use App\Enums\Delivery\DeliveryOrigin;
use App\Enums\Delivery\OutboxKind;
use App\Enums\Identity\BotChatState;
use App\Enums\Radar\HideRuleKind;
use App\Models\AccessGrant;
use App\Models\BlockedAuthor;
use App\Models\HiddenListing;
use App\Models\ListingMark;
use App\Models\ListingRef;
use App\Models\Radar;
use App\Models\RadarDelivery;
use App\Models\RadarHideRule;
use App\Models\RadarOutboxItem;
use App\Models\User;
use App\Services\Delivery\Contracts\RadarOutbox;
use App\Services\Delivery\Contracts\RadarSender;
use App\Services\Delivery\DatabaseClock;
use App\Services\Delivery\DatabaseRadarOutbox;
use App\Services\Delivery\DeliveryEligibility;
use App\Services\Delivery\DeliveryLedger;
use App\Services\Delivery\NullRadarSender;
use App\Services\Delivery\OutboxItem;
use App\Services\Listings\ListingPointer;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/*
 * WP-46, step 4 (tasks `KV-BE-109`, `KV-BE-110`; `15` §3.6 rows 6–8): the outbox the bot's sender works off.
 * `dueFor()` lists a user's unsent, unfailed rows not held by a fresh claim whose release time has come, in the order
 * of their match; `dueUsers()` the users that have one. `claim()` locks the row and refuses a sent, failed, freshly
 * claimed or not yet due row, checks the eligibility again (radar, access, chat, hidden listing, blocked author, hide
 * rule, rented mark) and claims the listing in the ledger with the origin of the row's kind — an ineligible row fails
 * as `ineligible`, a listing the user received already as `duplicate`. `markSent()` stores the message, `markFailed()`
 * backs a transient failure off 1, 5, 15 minutes and fails it for good at the fifth attempt, `defer()` moves it
 * without an attempt; both release the ledger claim, so the next claim of the row is not a duplicate.
 */

beforeEach(function (): void {
    Date::setTestNow('2026-11-27 05:00:00');
    config(['radar.require_chat' => false]);
    $this->user = User::factory()->create();
    $this->radar = Radar::factory()->for($this->user)->create();
    $this->outbox = app(RadarOutbox::class);
});

/** @param  array<string, mixed>  $attributes */
function outboxRow(Radar $radar, array $attributes = []): RadarOutboxItem
{
    return RadarOutboxItem::factory()->radar($radar)->create(['listing_number' => 100001, 'source_channel' => 'kvartiry_tashkent', 'source_post_id' => 501, ...$attributes]);
}

function outboxItem(RadarOutboxItem $row): OutboxItem
{
    return OutboxItem::fromModel($row->fresh() ?? $row);
}

/** Makes the row of 100001 ineligible in one way; the reason `DeliveryEligibility` gives for it. */
function makeIneligible(string $case, User $user, Radar $radar, RadarOutboxItem $row): string
{
    switch ($case) {
        case 'radar deleted':
            $radar->delete();

            return 'radar_gone';
        case 'no radar':
            $row->forceFill(['radar_id' => null])->save();

            return 'radar_gone';
        case 'radar of another user':
            $row->forceFill(['radar_id' => Radar::factory()->create()->id])->save();

            return 'radar_gone';
        case 'radar paused':
            $radar->forceFill(['active' => false, 'paused_at' => now()])->save();

            return 'radar_paused';
        case 'user blocked':
            AccessGrant::factory()->blocked()->create(['user_id' => $user->id]);

            return 'access_blocked';
        case 'chat unreachable':
            config(['radar.require_chat' => true]);
            $user->forceFill(['bot_chat_state' => BotChatState::Blocked])->save();

            return 'chat_unreachable';
        case 'listing hidden':
            HiddenListing::factory()->create(['user_id' => $user->id, 'listing_number' => 100001]);

            return 'listing_hidden';
        case 'author blocked':
            ListingRef::factory()->ofAuthor('phone:'.str_repeat('a', 32))->create(['listing_number' => 100001]);
            BlockedAuthor::factory()->create(['user_id' => $user->id, 'author_key' => 'phone:'.str_repeat('a', 32)]);

            return 'author_blocked';
        case 'hide rule on the channel':
            RadarHideRule::factory()->create(['radar_id' => $radar->id, 'kind' => HideRuleKind::Channel, 'target' => 'kvartiry_tashkent']);

            return 'hide_rule';
        case 'hide rule on the district':
            ListingRef::factory()->create(['listing_number' => 100001, 'district_code' => 'chilanzar']);
            RadarHideRule::factory()->create(['radar_id' => $radar->id, 'kind' => HideRuleKind::District, 'target' => 'chilanzar']);

            return 'hide_rule';
        case 'hide rule on the author':
            ListingRef::factory()->ofAuthor('phone:'.str_repeat('b', 32))->create(['listing_number' => 100001]);
            RadarHideRule::factory()->create(['radar_id' => $radar->id, 'kind' => HideRuleKind::Author, 'target' => 'phone:'.str_repeat('b', 32)]);

            return 'hide_rule';
        case 'rented by votes':
            ListingMark::factory()->create(['listing_number' => 100001]);

            return 'listing_rented';
    }

    throw new LogicException("Unknown case {$case}.");
}

it('is the database outbox, with no sender bound before WP-57', function (): void {
    expect(app(RadarOutbox::class))->toBeInstanceOf(DatabaseRadarOutbox::class)
        ->and(app(RadarSender::class))->toBeInstanceOf(NullRadarSender::class);
});

it('rebuilds the item the sender sees from its row', function (): void {
    $row = outboxRow($this->radar, ['kind' => OutboxKind::QuietHold, 'matched_at' => '2026-11-27 04:00:00', 'release_at' => '2026-11-27 04:30:00']);

    $item = outboxItem($row);

    expect($item->id)->toBe($row->id)
        ->and($item->userId)->toBe($this->user->id)
        ->and($item->radarId)->toBe($this->radar->id)
        ->and($item->listing)->toEqual(new ListingPointer(100001, 'kvartiry_tashkent', 501))
        ->and($item->kind)->toBe(OutboxKind::QuietHold)
        ->and($item->matchedAt->toDateTimeString())->toBe('2026-11-27 04:00:00')
        ->and($item->releaseAt->toDateTimeString())->toBe('2026-11-27 04:30:00');
});

it('lists the due items of a user in the order of their match, and only those', function (): void {
    $later = outboxRow($this->radar, ['listing_number' => 100001, 'matched_at' => '2026-11-27 04:50:00']);
    $earlier = outboxRow($this->radar, ['listing_number' => 100002, 'matched_at' => '2026-11-27 04:40:00']);
    $stale = outboxRow($this->radar, ['listing_number' => 100003, 'matched_at' => '2026-11-27 04:30:00', 'claimed_at' => '2026-11-27 04:54:59']);
    outboxRow($this->radar, ['listing_number' => 100004, 'release_at' => '2026-11-27 05:00:01']);
    outboxRow($this->radar, ['listing_number' => 100005, 'sent_at' => '2026-11-27 04:59:00']);
    outboxRow($this->radar, ['listing_number' => 100006, 'failed_at' => '2026-11-27 04:59:00', 'fail_reason' => 'blocked']);
    outboxRow($this->radar, ['listing_number' => 100007, 'claimed_at' => '2026-11-27 04:55:01']);
    outboxRow(Radar::factory()->create(), ['listing_number' => 100008]);

    $due = $this->outbox->dueFor($this->user, now());

    expect($due->map(fn (OutboxItem $item): int => $item->id)->all())->toBe([$stale->id, $earlier->id, $later->id])
        ->and($due->first())->toBeInstanceOf(OutboxItem::class);
});

it('lists every user with something due once, by the clock it is given', function (): void {
    $due = User::factory()->create();
    $later = User::factory()->create();
    $stale = User::factory()->create();
    $done = User::factory()->create();
    RadarOutboxItem::factory()->count(2)->create(['user_id' => $due->id]);
    RadarOutboxItem::factory()->create(['user_id' => $later->id, 'release_at' => '2026-11-27 06:00:00']);
    RadarOutboxItem::factory()->create(['user_id' => $stale->id, 'claimed_at' => '2026-11-27 04:00:00']);
    RadarOutboxItem::factory()->create(['user_id' => $done->id, 'sent_at' => '2026-11-27 04:00:00']);

    expect($this->outbox->dueUsers(now())->all())->toBe([$due->id, $stale->id])
        ->and($this->outbox->dueUsers(now()->addHours(2))->all())->toBe([$due->id, $later->id, $stale->id])
        ->and($this->outbox->dueUsers(now()->subHours(2))->all())->toBe([]);
});

it('pages through many due users', function (): void {
    $users = User::factory()->count(5)->create();
    foreach ($users as $user) {
        RadarOutboxItem::factory()->create(['user_id' => $user->id]);
    }

    expect((new DatabaseRadarOutbox(app(DeliveryLedger::class), app(DeliveryEligibility::class), page: 2))->dueUsers(now())->all())
        ->toBe($users->pluck('id')->all());
});

it('reads the database clock, which the frozen clock of the worker does not move', function (): void {
    $clock = app(DatabaseClock::class)->now();

    expect(abs($clock->getTimestamp() - time()))->toBeLessThan(5)
        ->and($clock->getTimezone()->getName())->toBe('UTC')
        ->and($clock->toDateTimeString())->not->toBe(now()->toDateTimeString());
});

it('claims a due item and the listing in the ledger with the origin of its kind', function (OutboxKind $kind, DeliveryOrigin $origin): void {
    $row = outboxRow($this->radar, ['kind' => $kind]);

    expect($this->outbox->claim(outboxItem($row)))->toBeTrue()
        ->and($row->fresh()?->claimed_at?->toDateTimeString())->toBe('2026-11-27 05:00:00');

    $claim = RadarDelivery::query()->sole();

    expect($claim->user_id)->toBe($this->user->id)
        ->and($claim->listing_number)->toBe(100001)
        ->and($claim->source_channel)->toBe('kvartiry_tashkent')
        ->and($claim->source_post_id)->toBe(501)
        ->and($claim->first_radar_id)->toBe($this->radar->id)
        ->and($claim->origin)->toBe($origin);
})->with([
    'instant' => [OutboxKind::Instant, DeliveryOrigin::Instant],
    'held over quiet hours' => [OutboxKind::QuietHold, DeliveryOrigin::Digest],
    'digest' => [OutboxKind::Digest, DeliveryOrigin::Digest],
]);

it('refuses an item that is sent, failed, freshly claimed or not due yet, and changes nothing', function (array $state): void {
    $row = outboxRow($this->radar, $state);
    $before = $row->fresh()?->toArray();

    expect($this->outbox->claim(outboxItem($row)))->toBeFalse()
        ->and($row->fresh()?->toArray())->toBe($before)
        ->and(RadarDelivery::query()->count())->toBe(0);
})->with([
    'sent' => [['sent_at' => '2026-11-27 04:59:00']],
    'failed' => [['failed_at' => '2026-11-27 04:59:00', 'fail_reason' => 'blocked']],
    'claimed a minute ago' => [['claimed_at' => '2026-11-27 04:59:00']],
    'claimed just under the timeout ago' => [['claimed_at' => '2026-11-27 04:55:01']],
    'not due yet' => [['release_at' => '2026-11-27 05:00:01']],
]);

it('refuses an item whose row is gone', function (): void {
    $item = outboxItem(outboxRow($this->radar));
    RadarOutboxItem::query()->delete();

    expect($this->outbox->claim($item))->toBeFalse()
        ->and(RadarDelivery::query()->count())->toBe(0);
});

it('claims again an item whose claim went stale, the run that held it having died', function (): void {
    $row = outboxRow($this->radar);
    expect($this->outbox->claim(outboxItem($row)))->toBeTrue();

    Date::setTestNow('2026-11-27 05:05:00');

    expect($this->outbox->claim(outboxItem($row)))->toBeTrue()
        ->and($row->fresh()?->claimed_at?->toDateTimeString())->toBe('2026-11-27 05:05:00')
        ->and($row->fresh()?->failed_at)->toBeNull()
        ->and(RadarDelivery::query()->sole()->delivered_at->toDateTimeString())->toBe('2026-11-27 05:05:00');
});

it('refuses an ineligible item and fails it as ineligible, one case at a time', function (string $case): void {
    $row = outboxRow($this->radar);
    $reason = makeIneligible($case, $this->user, $this->radar, $row);
    $item = outboxItem($row);

    expect(app(DeliveryEligibility::class)->check($this->user->fresh() ?? $this->user, Radar::query()->find($item->radarId), $item->listing))->toBe($reason)
        ->and($this->outbox->claim($item))->toBeFalse();

    $row = $row->fresh();

    expect($row?->failed_at?->toDateTimeString())->toBe('2026-11-27 05:00:00')
        ->and($row?->fail_reason)->toBe('ineligible')
        ->and($row?->claimed_at)->toBeNull()
        ->and(RadarDelivery::query()->count())->toBe(0);
})->with([
    'radar deleted', 'no radar', 'radar of another user', 'radar paused', 'user blocked', 'chat unreachable',
    'listing hidden', 'author blocked', 'hide rule on the channel', 'hide rule on the district',
    'hide rule on the author', 'rented by votes',
]);

it('resolves the vote detector\'s switch before the claim\'s transaction, where a first insert of Pennant could abort it', function (): void {
    $row = outboxRow($this->radar);
    $base = DB::transactionLevel();
    $levels = [];
    DB::listen(function (QueryExecuted $query) use (&$levels): void {
        if (str_starts_with(strtolower(ltrim($query->sql)), 'insert') && str_contains($query->sql, 'features')) {
            $levels[] = DB::transactionLevel();
        }
    });

    expect($this->outbox->claim(outboxItem($row)))->toBeTrue()
        ->and($levels)->not->toBe([])
        ->and(array_unique($levels))->toBe([$base]);
});

it('finds an eligible item eligible, with a chat that is not active while no chat is required', function (): void {
    $this->user->forceFill(['bot_chat_state' => BotChatState::Never])->save();
    RadarHideRule::factory()->create(['radar_id' => $this->radar->id, 'kind' => HideRuleKind::Channel, 'target' => 'other_channel']);
    AccessGrant::factory()->create(['user_id' => $this->user->id]);
    ListingMark::factory()->create(['listing_number' => 100001, 'rented_at' => null]);

    expect(app(DeliveryEligibility::class)->check($this->user, $this->radar, new ListingPointer(100001, 'kvartiry_tashkent', 501)))->toBeNull();
});

it('reads the channel of a hide rule from listing_refs when the item has none', function (): void {
    ListingRef::factory()->create(['listing_number' => 100001, 'source_channel' => 'Kvartiry_Tashkent']);
    RadarHideRule::factory()->create(['radar_id' => $this->radar->id, 'kind' => HideRuleKind::Channel, 'target' => 'kvartiry_tashkent']);

    expect(app(DeliveryEligibility::class)->check($this->user, $this->radar, new ListingPointer(100001, null, null)))->toBe('hide_rule');
});

it('refuses a listing the user received already and fails it as a duplicate, keeping the ledger row', function (): void {
    app(DeliveryLedger::class)->claim($this->user, new ListingPointer(100001, null, null), null, DeliveryOrigin::Starter);
    $row = outboxRow($this->radar);

    expect($this->outbox->claim(outboxItem($row)))->toBeFalse()
        ->and($row->fresh()?->fail_reason)->toBe('duplicate')
        ->and($row->fresh()?->failed_at)->not->toBeNull()
        ->and(RadarDelivery::query()->sole()->origin)->toBe(DeliveryOrigin::Starter);
});

it('marks a sent item with its message, in the ledger too', function (): void {
    $item = outboxItem(outboxRow($this->radar));
    $this->outbox->claim($item);

    Date::setTestNow('2026-11-27 05:00:02');
    $this->outbox->markSent($item, -1009876543210, 4711);

    expect(RadarOutboxItem::query()->sole()->sent_at?->toDateTimeString())->toBe('2026-11-27 05:00:02')
        ->and(RadarDelivery::query()->sole()->chat_id)->toBe(-1009876543210)
        ->and(RadarDelivery::query()->sole()->message_id)->toBe(4711)
        ->and($this->outbox->dueFor($this->user, now()->addDay())->all())->toBe([]);
});

it('backs a transient failure off 1, 5, 15 and 15 minutes and fails it for good at the fifth attempt', function (): void {
    $row = outboxRow($this->radar);

    foreach ([1, 5, 15, 15] as $attempt => $minutes) {
        expect($this->outbox->claim(outboxItem($row)))->toBeTrue();

        $this->outbox->markFailed(outboxItem($row), 'timeout', permanent: false);
        $fresh = $row->fresh();

        expect($fresh?->attempts)->toBe($attempt + 1)
            ->and($fresh?->release_at?->toDateTimeString())->toBe(now()->addMinutes($minutes)->toDateTimeString())
            ->and($fresh?->claimed_at)->toBeNull()
            ->and($fresh?->failed_at)->toBeNull()
            ->and($fresh?->fail_reason)->toBe('timeout')
            ->and(RadarDelivery::query()->count())->toBe(0);

        Date::setTestNow($fresh?->release_at);
    }

    expect($this->outbox->claim(outboxItem($row)))->toBeTrue();
    $this->outbox->markFailed(outboxItem($row), 'timeout', permanent: false);
    $fresh = $row->fresh();

    expect($fresh?->attempts)->toBe(5)
        ->and($fresh?->failed_at?->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($fresh?->fail_reason)->toBe('timeout')
        ->and(RadarDelivery::query()->count())->toBe(0);
});

it('fails a permanent failure at once and releases the ledger claim, so a later delivery is possible', function (): void {
    $row = outboxRow($this->radar);
    $this->outbox->claim(outboxItem($row));

    $this->outbox->markFailed(outboxItem($row), 'chat_not_found', permanent: true);

    expect($row->fresh()?->failed_at?->toDateTimeString())->toBe('2026-11-27 05:00:00')
        ->and($row->fresh()?->fail_reason)->toBe('chat_not_found')
        ->and($row->fresh()?->attempts)->toBe(1)
        ->and($row->fresh()?->claimed_at)->toBeNull()
        ->and(RadarDelivery::query()->count())->toBe(0)
        ->and(app(DeliveryLedger::class)->delivered($this->user, [100001]))->toBe([]);
});

it('keeps a failure reason to the width of its column', function (): void {
    $row = outboxRow($this->radar);
    $this->outbox->claim(outboxItem($row));

    $this->outbox->markFailed(outboxItem($row), str_repeat('r', 40), permanent: true);

    expect($row->fresh()?->fail_reason)->toBe(str_repeat('r', 32));
});

it('defers an item without counting an attempt and releases its ledger claim, so the next claim is not a duplicate', function (): void {
    $row = outboxRow($this->radar);
    $this->outbox->claim(outboxItem($row));

    $this->outbox->defer(outboxItem($row), 90);
    $fresh = $row->fresh();

    expect($fresh?->release_at?->toDateTimeString())->toBe('2026-11-27 05:01:30')
        ->and($fresh?->attempts)->toBe(0)
        ->and($fresh?->claimed_at)->toBeNull()
        ->and($fresh?->failed_at)->toBeNull()
        ->and(RadarDelivery::query()->count())->toBe(0)
        ->and($this->outbox->dueFor($this->user, now())->all())->toBe([]);

    Date::setTestNow('2026-11-27 05:01:30');

    expect($this->outbox->claim(outboxItem($row)))->toBeTrue();
});

it('marks, fails and defers only an item it holds a claim on, and never releases a claim of another sender', function (): void {
    app(DeliveryLedger::class)->claim($this->user, new ListingPointer(100001, null, null), null, DeliveryOrigin::Starter);
    $row = outboxRow($this->radar);
    $before = $row->fresh()?->toArray();

    $this->outbox->markFailed(outboxItem($row), 'timeout', permanent: false);
    $this->outbox->markFailed(outboxItem($row), 'blocked', permanent: true);
    $this->outbox->defer(outboxItem($row), 60);

    expect($row->fresh()?->toArray())->toBe($before)
        ->and(RadarDelivery::query()->sole()->origin)->toBe(DeliveryOrigin::Starter);
});
