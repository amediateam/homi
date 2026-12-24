<?php

use App\Enums\AccessReason;
use App\Enums\Delivery\DeliveryOrigin;
use App\Enums\Delivery\OutboxKind;
use App\Enums\Identity\BotChatState;
use App\Enums\Radar\HideRuleKind;
use App\Exceptions\AccessDenied;
use App\Exceptions\Delivery\ClaimBlocked;
use App\Exceptions\Listings\DailyLimitReached;
use App\Exceptions\Sources\LegacyBusy;
use App\Exceptions\Sources\LegacyContractError;
use App\Exceptions\Sources\SourceNotFound;
use App\Exceptions\Sources\SourceUnavailable;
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
use App\Models\UserSetting;
use App\Services\Delivery\Contracts\RadarOutbox;
use App\Services\Delivery\Contracts\RadarSender;
use App\Services\Delivery\DatabaseClock;
use App\Services\Delivery\DatabaseRadarOutbox;
use App\Services\Delivery\DeliveryEligibility;
use App\Services\Delivery\DeliveryLedger;
use App\Services\Delivery\DeliveryPlanner;
use App\Services\Delivery\OutboxItem;
use App\Services\Delivery\TelegramRadarSender;
use App\Services\Listings\ListingPointer;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Sources\Legacy\LegacyListingSource;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\FakeListingSource;
use Tests\Support\ListingArrays;
use Tests\Support\SimulatedQueryFailure;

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
        case 'listing withdrawn':
            ListingRef::factory()->gone()->create(['listing_number' => 100001]);

            return 'listing_gone';
        case 'listing merged into another':
            ListingRef::factory()->create(['listing_number' => 100001, 'merged_into' => 100005]);

            return 'listing_merged';
    }

    throw new LogicException("Unknown case {$case}.");
}

it('is the database outbox, with the paced sender bound', function (): void {
    expect(app(RadarOutbox::class))->toBeInstanceOf(DatabaseRadarOutbox::class)
        ->and(app(RadarSender::class))->toBeInstanceOf(TelegramRadarSender::class);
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

    expect(app()->make(DatabaseRadarOutbox::class, ['page' => 2])->dueUsers(now())->all())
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

it('releases the ledger row of a stale claim without a send under way before it checks the item, so an ineligible one is not delivered for good', function (): void {
    $row = outboxRow($this->radar);
    expect($this->outbox->claim(outboxItem($row)))->toBeTrue();
    Date::setTestNow('2026-11-27 05:05:00');
    HiddenListing::factory()->create(['user_id' => $this->user->id, 'listing_number' => 100001]);

    expect($this->outbox->claim(outboxItem($row)))->toBeFalse()
        ->and($row->fresh()?->fail_reason)->toBe('ineligible')
        ->and(RadarDelivery::query()->count())->toBe(0)
        ->and(app(DeliveryLedger::class)->delivered($this->user, [100001]))->toBe([]);
});

it('claims again a stale claim older than the retention period, releasing its own ledger row whatever its age', function (): void {
    Date::setTestNow('2026-10-01 05:00:00');
    $row = outboxRow($this->radar);
    expect($this->outbox->claim(outboxItem($row)))->toBeTrue();

    Date::setTestNow('2026-11-02 05:00:00');

    expect($this->outbox->claim(outboxItem($row)))->toBeTrue()
        ->and($row->fresh()?->fail_reason)->toBeNull()
        ->and($row->fresh()?->claimed_at?->toDateTimeString())->toBe('2026-11-02 05:00:00')
        ->and(RadarDelivery::query()->sole()->delivered_at->toDateTimeString())->toBe('2026-11-02 05:00:00');
});

it('never releases a starter row when it settles a stale claim, so that listing still fails as a duplicate', function (): void {
    app(DeliveryLedger::class)->claim($this->user, new ListingPointer(100001, null, null), null, DeliveryOrigin::Starter);
    $row = outboxRow($this->radar, ['claimed_at' => '2026-11-27 04:00:00']);

    expect($this->outbox->claim(outboxItem($row)))->toBeFalse()
        ->and($row->fresh()?->fail_reason)->toBe('duplicate')
        ->and(RadarDelivery::query()->sole()->origin)->toBe(DeliveryOrigin::Starter);
});

it('fails a stale claim whose send was under way as an unknown outcome and keeps its ledger row, so it never leaves twice', function (): void {
    $row = outboxRow($this->radar);
    expect($this->outbox->claim(outboxItem($row)))->toBeTrue();
    $this->outbox->markSending([outboxItem($row)], now());
    expect($row->fresh()?->sending_at?->toDateTimeString())->toBe('2026-11-27 05:00:00');
    Date::setTestNow('2026-11-27 05:05:00');

    expect($this->outbox->claim(outboxItem($row)))->toBeFalse()
        ->and($row->fresh()?->failed_at?->toDateTimeString())->toBe('2026-11-27 05:05:00')
        ->and($row->fresh()?->fail_reason)->toBe('unknown_outcome')
        ->and($row->fresh()?->claimed_at)->toBeNull()
        ->and(app(DeliveryLedger::class)->delivered($this->user, [100001]))->toBe([100001])
        ->and($this->outbox->dueFor($this->user, CarbonImmutable::now()))->toHaveCount(0);
});

it('marks a send under way only on the rows it holds a claim on, in one statement', function (): void {
    $claimed = [outboxRow($this->radar), outboxRow($this->radar, ['listing_number' => 100002])];
    $unclaimed = outboxRow($this->radar, ['listing_number' => 100003]);
    $sent = outboxRow($this->radar, ['listing_number' => 100004, 'claimed_at' => '2026-11-27 04:59:00', 'sent_at' => '2026-11-27 04:59:30']);
    foreach ($claimed as $row) {
        expect($this->outbox->claim(outboxItem($row)))->toBeTrue();
    }
    $writes = 0;
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        $writes += str_starts_with(strtolower($query->sql), 'update') ? 1 : 0;
    });

    $this->outbox->markSending([...array_map(outboxItem(...), $claimed), outboxItem($unclaimed), outboxItem($sent)], now());

    expect($writes)->toBe(1)
        ->and(array_map(fn (RadarOutboxItem $row): ?string => $row->fresh()?->sending_at?->toDateTimeString(), $claimed))->toBe(['2026-11-27 05:00:00', '2026-11-27 05:00:00'])
        ->and($unclaimed->fresh()?->sending_at)->toBeNull()
        ->and($sent->fresh()?->sending_at)->toBeNull();
});

it('stamps a send under way only on the rows claimed at the send\'s moment, exact to the second, and answers their ids', function (): void {
    $moment = CarbonImmutable::parse('2026-11-27 05:00:00.700', 'UTC');
    $mine = [outboxRow($this->radar), outboxRow($this->radar, ['listing_number' => 100002])];
    $other = outboxRow($this->radar, ['listing_number' => 100003]);

    foreach ($mine as $row) {
        expect($this->outbox->claim(outboxItem($row), $moment))->toBeTrue();
    }

    expect($this->outbox->claim(outboxItem($other), $moment->subSecond()))->toBeTrue();

    $stamped = $this->outbox->markSending([...array_map(outboxItem(...), $mine), outboxItem($other)], $moment);

    expect($stamped)->toBe(array_map(fn (RadarOutboxItem $row): int => $row->id, $mine))
        ->and($other->fresh()?->sending_at)->toBeNull()
        ->and($this->outbox->markSending([outboxItem($other)], $moment))->toBe([])
        ->and($this->outbox->markSending([outboxItem($mine[0])], $moment))->toBe([]);
});

it('marks, fails, defers and fails as an unknown outcome only a row still claimed at the run\'s moment, never one another run claimed again', function (Closure $mark): void {
    $row = outboxRow($this->radar);
    $first = CarbonImmutable::now();
    expect($this->outbox->claim(outboxItem($row), $first))->toBeTrue();
    Date::setTestNow('2026-11-27 05:05:01');
    expect($this->outbox->claim(outboxItem($row)))->toBeTrue();
    $before = $row->fresh()?->toArray();

    $mark($this->outbox, outboxItem($row), $first);

    expect($row->fresh()?->toArray())->toBe($before)
        ->and($row->fresh()?->claimed_at?->toDateTimeString())->toBe('2026-11-27 05:05:01')
        ->and(RadarDelivery::query()->sole()->message_id)->toBeNull();
})->with([
    'sent' => [fn (RadarOutbox $outbox, OutboxItem $item, CarbonImmutable $at) => $outbox->markSent($item, -1009876543210, 4711, $at)],
    'failed for now' => [fn (RadarOutbox $outbox, OutboxItem $item, CarbonImmutable $at) => $outbox->markFailed($item, 'timeout', false, $at)],
    'failed for good' => [fn (RadarOutbox $outbox, OutboxItem $item, CarbonImmutable $at) => $outbox->markFailed($item, 'blocked', true, $at)],
    'deferred' => [fn (RadarOutbox $outbox, OutboxItem $item, CarbonImmutable $at) => $outbox->defer($item, 30, $at)],
    'an unknown outcome' => [fn (RadarOutbox $outbox, OutboxItem $item, CarbonImmutable $at) => $outbox->markUnknownOutcome($item, $at)],
]);

it('gives back the claims a send took when a later claim of it waits past the lock timeout, and leaves that row as it was', function (): void {
    $rows = [outboxRow($this->radar, ['kind' => OutboxKind::QuietHold, 'release_at' => '2026-11-27 03:00:00']), outboxRow($this->radar, ['listing_number' => 100002, 'kind' => OutboxKind::QuietHold, 'release_at' => '2026-11-27 03:00:00'])];
    $before = $rows[1]->fresh()?->toArray();
    DB::listen(function (QueryExecuted $query) use ($rows): void {
        if (str_starts_with($query->sql, 'select * from "radar_outbox" where "radar_outbox"."id" = ?') && $query->bindings === [$rows[1]->id]) {
            throw SimulatedQueryFailure::of('55P03');
        }
    });

    expect(fn () => $this->outbox->claimSend(array_map(outboxItem(...), $rows), CarbonImmutable::now()))->toThrow(ClaimBlocked::class);

    expect($rows[0]->fresh()?->claimed_at)->toBeNull()
        ->and($rows[0]->fresh()?->release_at->toDateTimeString())->toBe('2026-11-27 03:00:00')
        ->and($rows[1]->fresh()?->toArray())->toBe($before)
        ->and(RadarDelivery::query()->count())->toBe(0);
});

it('clears the mark of a send under way when the item is backed off, deferred or claimed again, so a later stale claim is no unknown outcome', function (Closure $retry): void {
    $row = outboxRow($this->radar);
    expect($this->outbox->claim(outboxItem($row)))->toBeTrue();
    $this->outbox->markSending([outboxItem($row)], now());
    $retry($this->outbox, outboxItem($row));

    expect($row->fresh()?->sending_at)->toBeNull();

    Date::setTestNow('2026-11-27 05:01:00');
    expect($this->outbox->claim(outboxItem($row)))->toBeTrue()
        ->and($row->fresh()?->sending_at)->toBeNull();

    Date::setTestNow('2026-11-27 05:06:00');
    expect($this->outbox->claim(outboxItem($row)))->toBeTrue()
        ->and($row->fresh()?->failed_at)->toBeNull();
})->with([
    'transient failure' => [fn (RadarOutbox $outbox, OutboxItem $item) => $outbox->markFailed($item, 'timeout', false, now())],
    'deferral' => [fn (RadarOutbox $outbox, OutboxItem $item) => $outbox->defer($item, 30, now())],
]);

it('claims a stale instant row again after a replan held it over quiet hours, its instant ledger row released', function (): void {
    UserSetting::factory()->for($this->user)->create(['quiet_start' => null, 'quiet_end' => null]);
    $row = outboxRow($this->radar);
    expect($this->outbox->claim(outboxItem($row)))->toBeTrue()
        ->and(RadarDelivery::query()->sole()->origin)->toBe(DeliveryOrigin::Instant);

    Date::setTestNow('2026-11-27 05:06:00');
    UserSetting::query()->whereKey($this->user->id)->update(['quiet_start' => '10:00:00', 'quiet_end' => '11:00:00']);
    app(DeliveryPlanner::class)->replanForUser($this->user->fresh() ?? $this->user);
    expect($row->fresh()?->kind)->toBe(OutboxKind::QuietHold)
        ->and($row->fresh()?->release_at->toDateTimeString())->toBe('2026-11-27 06:00:00');

    Date::setTestNow('2026-11-27 06:00:00');
    expect($this->outbox->claim(outboxItem($row)))->toBeTrue()
        ->and(RadarDelivery::query()->sole()->origin)->toBe(DeliveryOrigin::Digest);
});

it('fails an item whose send ended in an unknown outcome and keeps its ledger row', function (): void {
    $row = outboxRow($this->radar);
    expect($this->outbox->claim(outboxItem($row)))->toBeTrue();
    $this->outbox->markSending([outboxItem($row)], now());

    $this->outbox->markUnknownOutcome(outboxItem($row), now());

    expect($row->fresh()?->failed_at?->toDateTimeString())->toBe('2026-11-27 05:00:00')
        ->and($row->fresh()?->fail_reason)->toBe('unknown_outcome')
        ->and($row->fresh()?->attempts)->toBe(1)
        ->and(app(DeliveryLedger::class)->delivered($this->user, [100001]))->toBe([100001]);
});

it('holds an item at its claim while the user\'s quiet hours hold the moment, until their end, without failing or claiming it', function (OutboxKind $kind, string $at, bool $claimed, OutboxKind $after, string $releaseAt): void {
    UserSetting::factory()->for($this->user)->create(['quiet_start' => '23:00:00', 'quiet_end' => '08:00:00', 'digest_hours' => [9]]);
    $row = outboxRow($this->radar, ['kind' => $kind, 'matched_at' => '2026-11-27 17:58:00', 'release_at' => '2026-11-27 17:58:00', 'attempts' => 2]);
    Date::setTestNow($at);

    expect($this->outbox->claim(outboxItem($row)))->toBe($claimed)
        ->and($row->fresh()?->kind)->toBe($after)
        ->and($row->fresh()?->release_at->toDateTimeString())->toBe($releaseAt)
        ->and($row->fresh()?->failed_at)->toBeNull()
        ->and($row->fresh()?->attempts)->toBe(2)
        ->and(RadarDelivery::query()->count())->toBe($claimed ? 1 : 0);

    if (! $claimed) {
        expect($row->fresh()?->claimed_at)->toBeNull();
    }
})->with([
    'an instant item a second before the window' => [OutboxKind::Instant, '2026-11-27 17:59:59', true, OutboxKind::Instant, '2026-11-27 17:58:00'],
    'an instant item at the start of the window' => [OutboxKind::Instant, '2026-11-27 18:00:00', false, OutboxKind::QuietHold, '2026-11-28 03:00:00'],
    'an instant item late in the window' => [OutboxKind::Instant, '2026-11-28 02:59:59', false, OutboxKind::QuietHold, '2026-11-28 03:00:00'],
    'a digest item backed off into the window' => [OutboxKind::Digest, '2026-11-27 18:04:00', false, OutboxKind::Digest, '2026-11-28 03:00:00'],
    'an instant item at the end of the window' => [OutboxKind::Instant, '2026-11-28 03:00:00', true, OutboxKind::Instant, '2026-11-27 17:58:00'],
]);

it('defers an item by 15 minutes, without an attempt, while the access gate does not admit its user', function (Closure $arrange): void {
    $arrange($this->user);
    $row = outboxRow($this->radar, ['release_at' => '2026-11-27 04:00:00', 'attempts' => 1]);

    expect($this->outbox->claim(outboxItem($row)))->toBeFalse()
        ->and($row->fresh()?->release_at->toDateTimeString())->toBe('2026-11-27 05:15:00')
        ->and($row->fresh()?->attempts)->toBe(1)
        ->and($row->fresh()?->failed_at)->toBeNull()
        ->and($row->fresh()?->claimed_at)->toBeNull()
        ->and(RadarDelivery::query()->count())->toBe(0);
})->with([
    'the service is paused' => [fn (User $user) => config(['access.paused' => true])],
    'private mode, no admission' => [fn (User $user) => config(['access.mode' => 'private'])],
    'invite mode, no admission' => [fn (User $user) => config(['access.mode' => 'invite'])],
]);

it('claims an item of a user without a grant in open mode with a seat limit without admitting him, and touches no cached decision', function (): void {
    config(['access.mode' => 'open', 'access.max_seats' => 5]);
    $row = outboxRow($this->radar);

    expect($this->outbox->claim(outboxItem($row)))->toBeTrue()
        ->and(AccessGrant::query()->whereKey($this->user->id)->exists())->toBeFalse()
        ->and(Cache::has('access:decision:'.$this->user->id))->toBeFalse();
});

it('defers an item by 15 minutes, without an attempt, while every seat is taken, and admits nobody', function (): void {
    config(['access.mode' => 'open', 'access.max_seats' => 1]);
    AccessGrant::factory()->create();
    $row = outboxRow($this->radar, ['release_at' => '2026-11-27 04:00:00']);

    expect($this->outbox->claim(outboxItem($row)))->toBeFalse()
        ->and($row->fresh()?->release_at->toDateTimeString())->toBe('2026-11-27 05:15:00')
        ->and($row->fresh()?->attempts)->toBe(0)
        ->and($row->fresh()?->failed_at)->toBeNull()
        ->and(AccessGrant::query()->whereKey($this->user->id)->exists())->toBeFalse()
        ->and(RadarDelivery::query()->count())->toBe(0);
});

it('claims an item of an admitted user in private mode, and of a team account while the service is paused', function (): void {
    config(['access.mode' => 'private']);
    AccessGrant::factory()->create(['user_id' => $this->user->id]);
    expect($this->outbox->claim(outboxItem(outboxRow($this->radar))))->toBeTrue();

    config(['access.paused' => true]);
    $team = User::factory()->create(['is_team' => true]);
    AccessGrant::factory()->create(['user_id' => $team->id]);
    $radar = Radar::factory()->for($team)->create();

    expect($this->outbox->claim(outboxItem(outboxRow($radar, ['listing_number' => 100002]))))->toBeTrue();
});

/** Points the card feature at a fake legacy source whose card read files the listing's author, as the legacy driver does. */
function cardOnLegacy(?string $authorKey): FakeListingSource
{
    $source = new FakeListingSource;
    app()->instance(LegacyListingSource::class, $source);
    $features = config('sources.features');
    $features['source.listings.card']['default'] = ['*' => 'legacy'];
    config(['sources.features' => $features]);
    $source->details = function (int $number) use ($authorKey): ListingDetails {
        ListingRef::factory()->ofAuthor((string) $authorKey)->create(['listing_number' => $number, 'author_key' => $authorKey]);

        return ListingDetails::fromArray(ListingArrays::details(['number' => $number]));
    };

    return $source;
}

it('reads the card of a listing HOMI never filed, for a user who blocked an author, and refuses that author\'s listing', function (): void {
    $source = cardOnLegacy('phone:'.str_repeat('a', 32));
    BlockedAuthor::factory()->create(['user_id' => $this->user->id, 'author_key' => 'phone:'.str_repeat('a', 32)]);
    $row = outboxRow($this->radar);

    expect($this->outbox->claim(outboxItem($row)))->toBeFalse()
        ->and($row->fresh()?->fail_reason)->toBe('ineligible')
        ->and($source->callsOf('details'))->toHaveCount(1)
        ->and($source->callsOf('details')[0][2]->user)->toBeNull()
        ->and(RadarDelivery::query()->count())->toBe(0);
});

it('claims the listing of another author after the card read, and reads no card for a user who blocked nobody or a listing filed already', function (): void {
    $source = cardOnLegacy('phone:'.str_repeat('c', 32));
    BlockedAuthor::factory()->create(['user_id' => $this->user->id, 'author_key' => 'phone:'.str_repeat('a', 32)]);
    expect($this->outbox->claim(outboxItem(outboxRow($this->radar))))->toBeTrue()
        ->and($source->callsOf('details'))->toHaveCount(1);

    expect($this->outbox->claim(outboxItem(outboxRow($this->radar, ['listing_number' => 100001 + 1]))))->toBeTrue();
    ListingRef::factory()->ofAuthor('phone:'.str_repeat('d', 32))->create(['listing_number' => 100003]);
    expect($this->outbox->claim(outboxItem(outboxRow($this->radar, ['listing_number' => 100003]))))->toBeTrue()
        ->and($source->callsOf('details'))->toHaveCount(2);

    $other = User::factory()->create();
    expect($this->outbox->claim(outboxItem(outboxRow(Radar::factory()->for($other)->create(), ['listing_number' => 100004]))))->toBeTrue()
        ->and($source->callsOf('details'))->toHaveCount(2);
});

it('reads the card of a listing HOMI never filed for a radar that hides an author, and holds that author\'s listing back', function (): void {
    $source = cardOnLegacy('phone:'.str_repeat('b', 32));
    RadarHideRule::factory()->for($this->radar)->create(['kind' => HideRuleKind::Author, 'target' => 'phone:'.str_repeat('b', 32)]);
    $row = outboxRow($this->radar);

    expect($this->outbox->claim(outboxItem($row)))->toBeFalse()
        ->and($row->fresh()?->fail_reason)->toBe('ineligible')
        ->and(app(DeliveryEligibility::class)->check($this->user, $this->radar, new ListingPointer(100001, 'kvartiry_tashkent', 501)))->toBe('hide_rule')
        ->and($source->callsOf('details'))->toHaveCount(1)
        ->and(RadarDelivery::query()->count())->toBe(0);
});

it('sends the listing of another author through a radar that hides one', function (): void {
    $source = cardOnLegacy('phone:'.str_repeat('c', 32));
    RadarHideRule::factory()->for($this->radar)->create(['kind' => HideRuleKind::Author, 'target' => 'phone:'.str_repeat('b', 32)]);

    expect($this->outbox->claim(outboxItem(outboxRow($this->radar))))->toBeTrue()
        ->and($source->callsOf('details'))->toHaveCount(1);
});

it('reads no card for a rule that names no author, nor for an author rule of the user\'s other radar', function (Closure $rule): void {
    $source = cardOnLegacy('phone:'.str_repeat('b', 32));
    $rule($this->radar);

    expect($this->outbox->claim(outboxItem(outboxRow($this->radar))))->toBeTrue()
        ->and($source->callsOf('details'))->toBe([]);
})->with([
    'a channel rule' => [fn (Radar $radar) => RadarHideRule::factory()->for($radar)->create(['kind' => HideRuleKind::Channel, 'target' => 'other_channel'])],
    'a district rule' => [fn (Radar $radar) => RadarHideRule::factory()->for($radar)->create(['kind' => HideRuleKind::District, 'target' => 'chilanzar'])],
    'an author rule of another radar' => [fn (Radar $radar) => RadarHideRule::factory()->for(Radar::factory()->create(['user_id' => $radar->user_id]))->create(['kind' => HideRuleKind::Author, 'target' => 'phone:'.str_repeat('b', 32)])],
]);

it('makes the send of a radar that hides an author wait while the card cannot be read, and sends it once it can', function (): void {
    $source = cardOnLegacy('phone:'.str_repeat('c', 32));
    $source->failure = new SourceUnavailable;
    RadarHideRule::factory()->for($this->radar)->create(['kind' => HideRuleKind::Author, 'target' => 'phone:'.str_repeat('b', 32)]);
    $row = outboxRow($this->radar);

    expect($this->outbox->claim(outboxItem($row)))->toBeFalse()
        ->and($row->fresh()?->release_at->toDateTimeString())->toBe('2026-11-27 05:01:00')
        ->and($row->fresh()?->failed_at)->toBeNull()
        ->and(RadarDelivery::query()->count())->toBe(0);

    $source->failure = null;
    Date::setTestNow('2026-11-27 05:01:00');
    expect($this->outbox->claim(outboxItem($row)))->toBeTrue();
});

it('defers the item by 60 s, without an attempt, when the card of an unfiled listing cannot be read now', function (Closure $failure): void {
    $source = cardOnLegacy(null);
    $source->failure = $failure();
    BlockedAuthor::factory()->create(['user_id' => $this->user->id, 'author_key' => 'phone:'.str_repeat('a', 32)]);
    $row = outboxRow($this->radar);

    expect($this->outbox->claim(outboxItem($row)))->toBeFalse()
        ->and($row->fresh()?->release_at->toDateTimeString())->toBe('2026-11-27 05:01:00')
        ->and($row->fresh()?->failed_at)->toBeNull()
        ->and($row->fresh()?->attempts)->toBe(0)
        ->and(RadarDelivery::query()->count())->toBe(0);
})->with([
    'source unavailable' => [fn (): Throwable => new SourceUnavailable],
    'legacy paused' => [fn (): Throwable => new AccessDenied(AccessReason::Paused)],
    'daily limit' => [fn (): Throwable => new DailyLimitReached(3600)],
]);

it('reads no card while the access gate keeps the user out or his quiet hours hold the moment, and moves the item as it would', function (Closure $arrange, string $releaseAt): void {
    $source = cardOnLegacy('phone:'.str_repeat('c', 32));
    BlockedAuthor::factory()->create(['user_id' => $this->user->id, 'author_key' => 'phone:'.str_repeat('a', 32)]);
    $arrange($this->user);
    $row = outboxRow($this->radar);

    expect($this->outbox->claim(outboxItem($row)))->toBeFalse()
        ->and($row->fresh()?->release_at->toDateTimeString())->toBe($releaseAt)
        ->and($source->callsOf('details'))->toBe([])
        ->and($row->fresh()?->author_checks)->toBe(0);
})->with([
    'the service paused' => [fn (User $user) => config(['access.paused' => true]), '2026-11-27 05:15:00'],
    'quiet hours' => [fn (User $user) => UserSetting::factory()->for($user)->create(['quiet_start' => '09:00:00', 'quiet_end' => '11:00:00']), '2026-11-27 06:00:00'],
]);

it('never counts a card read that contention or an outage refused, however often, so such an item waits and is never failed for it', function (Closure $failure): void {
    $source = cardOnLegacy(null);
    $source->failure = $failure();
    BlockedAuthor::factory()->create(['user_id' => $this->user->id, 'author_key' => 'phone:'.str_repeat('a', 32)]);
    $row = outboxRow($this->radar);

    foreach (range(1, 15) as $round) {
        expect($this->outbox->claim(outboxItem($row)))->toBeFalse();
        Date::setTestNow($row->fresh()?->release_at);
    }

    expect($row->fresh()?->author_checks)->toBe(0)
        ->and($row->fresh()?->failed_at)->toBeNull()
        ->and($source->callsOf('details'))->toHaveCount(15);
    foreach ($source->callsOf('details') as [, , $context]) {
        expect($context->noWait)->toBeTrue();
    }
})->with([
    'the limiter full' => [fn (): Throwable => new LegacyBusy],
    'source unavailable' => [fn (): Throwable => new SourceUnavailable],
    'legacy paused' => [fn (): Throwable => new AccessDenied(AccessReason::Paused)],
    'daily limit' => [fn (): Throwable => new DailyLimitReached(3600)],
]);

it('counts a card read refused for a reason of its own and fails the item as author_unchecked at the tenth, logging ids only', function (Closure $failure, int $logged): void {
    Log::spy();
    $source = cardOnLegacy(null);
    $source->failure = $failure();
    BlockedAuthor::factory()->create(['user_id' => $this->user->id, 'author_key' => 'phone:'.str_repeat('a', 32)]);
    $row = outboxRow($this->radar);

    foreach (range(1, 9) as $round) {
        expect($this->outbox->claim(outboxItem($row)))->toBeFalse()
            ->and($row->fresh()?->author_checks)->toBe($round)
            ->and($row->fresh()?->failed_at)->toBeNull();
        Date::setTestNow($row->fresh()?->release_at);
    }

    expect($this->outbox->claim(outboxItem($row)))->toBeFalse()
        ->and($row->fresh()?->fail_reason)->toBe('author_unchecked')
        ->and($row->fresh()?->author_checks)->toBe(10)
        ->and(RadarDelivery::query()->count())->toBe(0);
    if ($logged === 0) {
        Log::shouldNotHaveReceived('error');
    } else {
        Log::shouldHaveReceived('error')->times($logged)->with(
            'A card read of the radar author check failed; the item waits.',
            ['user' => $this->user->id, 'listing' => $row->listing_number, 'exception' => LogicException::class],
        );
    }
})->with([
    'a contract error, which the legacy client logs' => [fn (): Throwable => LegacyContractError::key('/ads/{id}', 'author'), 0],
    'any other throwable' => [fn (): Throwable => new LogicException('A full card files its contact: phone:'.str_repeat('b', 32)), 10],
]);

it('fails the item as ineligible when the card source does not know an unfiled listing', function (): void {
    $source = cardOnLegacy(null);
    $source->failure = new SourceNotFound;
    BlockedAuthor::factory()->create(['user_id' => $this->user->id, 'author_key' => 'phone:'.str_repeat('a', 32)]);
    $row = outboxRow($this->radar);

    expect($this->outbox->claim(outboxItem($row)))->toBeFalse()
        ->and($row->fresh()?->fail_reason)->toBe('ineligible');
});

it('claims an instant item of a user whose stored quiet window has equal ends: 24 hours count as off', function (): void {
    UserSetting::factory()->for($this->user)->create(['quiet_start' => '10:00:00', 'quiet_end' => '10:00:00']);

    expect($this->outbox->claim(outboxItem(outboxRow($this->radar))))->toBeTrue();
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
    'hide rule on the author', 'rented by votes', 'listing withdrawn', 'listing merged into another',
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
    $this->outbox->markSent($item, -1009876543210, 4711, CarbonImmutable::parse('2026-11-27 05:00:00'));

    expect(RadarOutboxItem::query()->sole()->sent_at?->toDateTimeString())->toBe('2026-11-27 05:00:02')
        ->and(RadarDelivery::query()->sole()->chat_id)->toBe(-1009876543210)
        ->and(RadarDelivery::query()->sole()->message_id)->toBe(4711)
        ->and($this->outbox->dueFor($this->user, now()->addDay())->all())->toBe([]);
});

it('backs a transient failure off 1, 5, 15 and 15 minutes and fails it for good at the fifth attempt', function (): void {
    $row = outboxRow($this->radar);

    foreach ([1, 5, 15, 15] as $attempt => $minutes) {
        expect($this->outbox->claim(outboxItem($row)))->toBeTrue();

        $this->outbox->markFailed(outboxItem($row), 'timeout', permanent: false, claimedAt: now());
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
    $this->outbox->markFailed(outboxItem($row), 'timeout', permanent: false, claimedAt: now());
    $fresh = $row->fresh();

    expect($fresh?->attempts)->toBe(5)
        ->and($fresh?->failed_at?->toDateTimeString())->toBe(now()->toDateTimeString())
        ->and($fresh?->fail_reason)->toBe('timeout')
        ->and(RadarDelivery::query()->count())->toBe(0);
});

it('fails a permanent failure at once and releases the ledger claim, so a later delivery is possible', function (): void {
    $row = outboxRow($this->radar);
    $this->outbox->claim(outboxItem($row));

    $this->outbox->markFailed(outboxItem($row), 'chat_not_found', permanent: true, claimedAt: now());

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

    $this->outbox->markFailed(outboxItem($row), str_repeat('r', 40), permanent: true, claimedAt: now());

    expect($row->fresh()?->fail_reason)->toBe(str_repeat('r', 32));
});

it('defers an item without counting an attempt and releases its ledger claim, so the next claim is not a duplicate', function (): void {
    $row = outboxRow($this->radar);
    $this->outbox->claim(outboxItem($row));

    $this->outbox->defer(outboxItem($row), 90, now());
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

    $this->outbox->markFailed(outboxItem($row), 'timeout', permanent: false, claimedAt: now());
    $this->outbox->markFailed(outboxItem($row), 'blocked', permanent: true, claimedAt: now());
    $this->outbox->defer(outboxItem($row), 60, now());

    expect($row->fresh()?->toArray())->toBe($before)
        ->and(RadarDelivery::query()->sole()->origin)->toBe(DeliveryOrigin::Starter);
});
