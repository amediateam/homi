<?php

use App\Enums\Delivery\DeliveryOrigin;
use App\Enums\Delivery\OutboxKind;
use App\Jobs\Radar\DeliverRadarItems;
use App\Models\Radar;
use App\Models\RadarDelivery;
use App\Models\RadarFilterSet;
use App\Models\RadarOutboxItem;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Delivery\Contracts\RadarOutbox;
use App\Services\Delivery\DeliveryLedger;
use App\Services\Delivery\OutboxItem;
use App\Services\Delivery\RadarMatcher;
use App\Services\Listings\ListingPointer;
use App\Services\Sources\Data\ListingSummary;
use Carbon\CarbonImmutable;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeRadarSender;
use Tests\Support\ListingArrays;
use Tests\Support\PairFailureGuard;

/*
 * WP-46 (`15` §3.5 row 1, §3.6 rows 6 and 7; SEC-REQ-015): races of the delivery, each child process in its own
 * PostgreSQL connection after a shared start time.
 *
 * - Two delivery runs of one user overlap — `DeliverRadarItems` is unique only until it starts processing, so a run
 *   re-dispatched after a deferral and a run of `radar:release` may claim the same outbox row at once. Each child
 *   rebuilds the item from its row id and calls `RadarOutbox::claim()`. `claim()` locks the row (`FOR UPDATE`) in its
 *   transaction, so the second claim waits, reads the committed claim and refuses: exactly one run may send, and the
 *   ledger holds one row. The user has no quiet hours: the claim holds an item inside them, and these children run
 *   on the real clock.
 * - A radar deleted or paused while a poll fans a listing out: one child holds the delete (or the pause) open in its
 *   transaction for 1.5 s; the other fans out 0.3 s later, so it read the radar in its chunk before the change
 *   committed. Its plan of the pair reads the radar again `FOR SHARE`, waits for the change and finds the radar gone or
 *   paused: nothing is planned after the change commits — without the listener, which these children do not raise.
 * - A starter claim racing a poll of the same listing: one child claims the listing in the ledger with origin
 *   `starter` and holds its transaction open for 1.5 s; the other fans the listing out 0.3 s later, so its read of the
 *   delivered set missed the uncommitted claim. Its plan takes the pair's lock (`DeliveryLedger::lockPair()`), which the
 *   starter claim holds, waits, reads the ledger again and plans nothing.
 * - Runs of one starter job reaching at once for the claim a dead run left: one takes it over (WP-54).
 * - A claim blocked past its lock timeout (DEC-114): one child holds the second outbox row of a digest slot locked for
 *   3 s; the delivery run of the user starts 0.5 s later with `delivery.claim_lock_timeout_ms` at 300, claims the first
 *   row and waits on the second. It answers within the timeout instead of outliving its claims' moment: the run ends
 *   without a failed job, gives the first claim back, sends nothing and dispatches itself again 5 s later.
 */

/** A child that claims the outbox row after the start time and answers whether it may send. */
function deliveryClaimTask(int $rowId, float $startAt): Closure
{
    return static function () use ($rowId, $startAt): bool {
        config(['radar.require_chat' => false]);
        $item = OutboxItem::fromModel(RadarOutboxItem::query()->findOrFail($rowId));
        $outbox = app(RadarOutbox::class);

        if ($startAt > microtime(true)) {
            time_sleep_until($startAt);
        }

        return $outbox->claim($item);
    };
}

/** @return list<Closure(): bool> */
function deliveryClaimTasks(int $rowId, int $count): array
{
    $startAt = microtime(true) + 2.0;
    $tasks = [];

    for ($task = 0; $task < $count; $task++) {
        $tasks[] = deliveryClaimTask($rowId, $startAt);
    }

    return $tasks;
}

it('lets one of two workers claiming one item win', function (): void {
    $user = User::factory()->create();
    UserSetting::factory()->for($user)->create(['quiet_start' => null, 'quiet_end' => null]);
    $row = RadarOutboxItem::factory()->radar(Radar::factory()->for($user)->create())->create(['listing_number' => 100001]);

    $answers = concurrently(deliveryClaimTasks($row->id, 2));
    sort($answers);

    expect($answers)->toBe([false, true])
        ->and($row->fresh()?->claimed_at)->not->toBeNull()
        ->and($row->fresh()?->failed_at)->toBeNull()
        ->and(RadarDelivery::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('lets one of eight workers claiming one item win, and fails none of the others as a duplicate', function (): void {
    $user = User::factory()->create();
    UserSetting::factory()->for($user)->create(['quiet_start' => null, 'quiet_end' => null]);
    $row = RadarOutboxItem::factory()->radar(Radar::factory()->for($user)->create())->create(['listing_number' => 100001]);

    $answers = concurrently(deliveryClaimTasks($row->id, 8));
    $outcomes = array_count_values(array_map(fn (bool $won): string => $won ? 'won' : 'refused', $answers));
    ksort($outcomes);

    expect($outcomes)->toBe(['refused' => 7, 'won' => 1])
        ->and($row->fresh()?->fail_reason)->toBeNull()
        ->and(RadarDelivery::query()->where('user_id', $user->id)->count())->toBe(1);
});

/** A child that changes the radar (`delete` or `pause`) in a transaction it holds open for 1.5 s. */
function radarChangeTask(string $radarId, string $change, float $startAt): Closure
{
    return static function () use ($radarId, $change, $startAt): bool {
        Radar::query()->findOrFail($radarId);

        if ($startAt > microtime(true)) {
            time_sleep_until($startAt);
        }

        return DB::transaction(function () use ($radarId, $change): bool {
            $changed = $change === 'delete'
                ? Radar::query()->whereKey($radarId)->delete() === 1
                : Radar::query()->whereKey($radarId)->update(['active' => false, 'paused_at' => now()]) === 1;
            usleep(1_500_000);

            return $changed;
        });
    };
}

/** A child that claims the listing as a starter in a transaction it holds open for 1.5 s. */
function starterClaimTask(int $userId, string $radarId, int $number, float $startAt): Closure
{
    return static function () use ($userId, $radarId, $number, $startAt): bool {
        $user = User::query()->findOrFail($userId);
        $radar = Radar::query()->findOrFail($radarId);
        $ledger = app(DeliveryLedger::class);

        if ($startAt > microtime(true)) {
            time_sleep_until($startAt);
        }

        return DB::transaction(function () use ($ledger, $user, $radar, $number): bool {
            $claimed = $ledger->claim($user, new ListingPointer($number, 'kvartiry_tashkent', 501), $radar, DeliveryOrigin::Starter);
            usleep(1_500_000);

            return $claimed;
        });
    };
}

/**
 * A child that fans the listing out for the set after the start time: how many pairs it planned. The parent's guard
 * does not reach a child, so it installs its own: a pair that threw fails the child, and the test with it.
 */
function fanOutTask(string $setKey, int $number, float $startAt): Closure
{
    return static function () use ($setKey, $number, $startAt): int {
        PairFailureGuard::install();
        config(['radar.require_chat' => false, 'radar.fanout_chunk' => 500]);
        $set = RadarFilterSet::query()->findOrFail($setKey);
        $listing = ListingSummary::fromArray(ListingArrays::preview(['number' => $number, 'source_ref' => ['channel' => 'kvartiry_tashkent', 'post_id' => 501]]));
        $matcher = app(RadarMatcher::class);

        if ($startAt > microtime(true)) {
            time_sleep_until($startAt);
        }

        return $matcher->fanOut($set, $listing);
    };
}

it('plans nothing for a radar deleted or paused while its poll fans a listing out, once the change commits', function (string $change): void {
    $radar = Radar::factory()->filters(['price_max' => 700])->create();
    $set = RadarFilterSet::factory()->filters(['price_max' => 700])->create();
    $startAt = microtime(true) + 2.0;

    [$changed, $planned] = concurrently([
        radarChangeTask($radar->id, $change, $startAt),
        fanOutTask($set->key, 100001, $startAt + 0.3),
    ]);

    expect($changed)->toBeTrue()
        ->and($planned)->toBe(0)
        ->and(RadarOutboxItem::query()->count())->toBe(0);
})->with(['delete', 'pause']);

it('plans nothing for a listing a starter claim holds while a poll of the same listing runs', function (): void {
    $radar = Radar::factory()->filters(['price_max' => 700])->create();
    $set = RadarFilterSet::factory()->filters(['price_max' => 700])->create();
    $startAt = microtime(true) + 2.0;

    [$claimed, $planned] = concurrently([
        starterClaimTask($radar->user_id, $radar->id, 100001, $startAt),
        fanOutTask($set->key, 100001, $startAt + 0.3),
    ]);

    expect($claimed)->toBeTrue()
        ->and($planned)->toBe(0)
        ->and(RadarOutboxItem::query()->count())->toBe(0)
        ->and(RadarDelivery::query()->sole()->origin)->toBe(DeliveryOrigin::Starter);
});

/** A child that takes over the starter claim a dead run left, as the retry of its job does; whether it did. */
function starterTakeoverTask(int $userId, string $radarId, int $number, float $startAt): Closure
{
    return static function () use ($userId, $radarId, $number, $startAt): bool {
        $user = User::query()->findOrFail($userId);
        $radar = Radar::query()->findOrFail($radarId);
        $ledger = app(DeliveryLedger::class);

        if ($startAt > microtime(true)) {
            time_sleep_until($startAt);
        }

        return $ledger->adoptStarter($user, $number, $radar, 60);
    };
}

it('hands the starter claim of a dead run to one of four runs that reach for it at once', function (): void {
    $radar = Radar::factory()->create();
    RadarDelivery::factory()->create([
        'user_id' => $radar->user_id, 'listing_number' => 100001, 'first_radar_id' => $radar->id, 'origin' => DeliveryOrigin::Starter, 'delivered_at' => now()->subMinutes(2),
    ]);
    $startAt = microtime(true) + 2.0;

    $answers = concurrently(array_map(fn (int $copy): Closure => starterTakeoverTask($radar->user_id, $radar->id, 100001, $startAt), range(1, 4)));

    expect(array_filter($answers))->toHaveCount(1)
        ->and(RadarDelivery::query()->count())->toBe(1);
});

/** A child that holds the outbox row locked (`FOR UPDATE`) in a transaction for the given microseconds. */
function outboxRowLockTask(int $rowId, float $startAt, int $holdMicroseconds): Closure
{
    return static function () use ($rowId, $startAt, $holdMicroseconds): bool {
        RadarOutboxItem::query()->findOrFail($rowId);

        if ($startAt > microtime(true)) {
            time_sleep_until($startAt);
        }

        return DB::transaction(function () use ($rowId, $holdMicroseconds): bool {
            $locked = RadarOutboxItem::query()->whereKey($rowId)->lockForUpdate()->first() !== null;
            usleep($holdMicroseconds);

            return $locked;
        });
    };
}

/**
 * A child that runs the delivery job of the user with a lock timeout of 300 ms: how long it took, the calls of its
 * sender, the delays it dispatched itself with and the context of its warnings.
 */
function blockedDeliveryTask(int $userId, float $startAt): Closure
{
    return static function () use ($userId, $startAt): array {
        config(['radar.require_chat' => false, 'radar.matching_enabled' => true, 'delivery.claim_lock_timeout_ms' => 300]);
        Queue::fake();
        $sender = FakeRadarSender::bind();
        $warnings = [];
        Event::listen(MessageLogged::class, function (MessageLogged $logged) use (&$warnings): void {
            if ($logged->level === 'warning') {
                $warnings[] = $logged->context;
            }
        });

        if ($startAt > microtime(true)) {
            time_sleep_until($startAt);
        }

        $began = microtime(true);
        app()->call([new DeliverRadarItems($userId), 'handle']);

        return [
            'seconds' => round(microtime(true) - $began, 2),
            'calls' => $sender->calls,
            'delays' => Queue::pushed(DeliverRadarItems::class)->map(fn (DeliverRadarItems $job): mixed => $job->delay)->values()->all(),
            'warnings' => $warnings,
        ];
    };
}

it('ends a delivery run whose claim waits past the lock timeout within that timeout, gives the send\'s claims back and runs again', function (): void {
    $user = User::factory()->create();
    UserSetting::factory()->for($user)->create(['quiet_start' => null, 'quiet_end' => null]);
    $radar = Radar::factory()->for($user)->create();
    $release = now()->subMinute()->startOfMinute();
    RadarOutboxItem::factory()->radar($radar)->create(['listing_number' => 100001, 'kind' => OutboxKind::QuietHold, 'matched_at' => now()->subMinutes(5), 'release_at' => $release]);
    $second = RadarOutboxItem::factory()->radar($radar)->create(['listing_number' => 100002, 'kind' => OutboxKind::QuietHold, 'matched_at' => now()->subMinutes(4), 'release_at' => $release]);
    $startAt = microtime(true) + 2.0;

    [$locked, $run] = concurrently([
        outboxRowLockTask($second->id, $startAt, 3_000_000),
        blockedDeliveryTask($user->id, $startAt + 0.5),
    ]);

    expect($locked)->toBeTrue()
        ->and($run['seconds'])->toBeLessThan(1.5)
        ->and($run['calls'])->toBe([])
        ->and($run['delays'])->toBe([5])
        ->and($run['warnings'])->toBe([['user' => $user->id, 'item' => $second->id]])
        ->and(RadarOutboxItem::query()->whereNotNull('claimed_at')->count())->toBe(0)
        ->and(RadarOutboxItem::query()->pluck('release_at')->map(fn (CarbonImmutable $at): string => $at->toDateTimeString())->unique()->values()->all())->toBe([$release->toDateTimeString()])
        ->and(RadarDelivery::query()->count())->toBe(0);
});
