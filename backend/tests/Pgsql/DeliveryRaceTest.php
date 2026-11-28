<?php

use App\Models\Radar;
use App\Models\RadarDelivery;
use App\Models\RadarOutboxItem;
use App\Models\User;
use App\Services\Delivery\Contracts\RadarOutbox;
use App\Services\Delivery\OutboxItem;

/*
 * WP-46 (`15` §3.5 row 1, §3.6; SEC-REQ-015): two delivery runs of one user overlap — `DeliverRadarItems` is unique
 * only until it starts processing, so a run re-dispatched after a deferral and a run of `radar:release` may claim the
 * same outbox row at once. Each child process rebuilds the item from its row id and calls `RadarOutbox::claim()` in its
 * own PostgreSQL connection, after a shared start time. `claim()` locks the row (`FOR UPDATE`) in its transaction, so
 * the second claim waits, reads the committed claim and refuses: exactly one run may send, and the ledger holds one
 * row.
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
    $row = RadarOutboxItem::factory()->radar(Radar::factory()->for($user)->create())->create(['listing_number' => 100001]);

    $answers = concurrently(deliveryClaimTasks($row->id, 8));
    $outcomes = array_count_values(array_map(fn (bool $won): string => $won ? 'won' : 'refused', $answers));
    ksort($outcomes);

    expect($outcomes)->toBe(['refused' => 7, 'won' => 1])
        ->and($row->fresh()?->fail_reason)->toBeNull()
        ->and(RadarDelivery::query()->where('user_id', $user->id)->count())->toBe(1);
});
