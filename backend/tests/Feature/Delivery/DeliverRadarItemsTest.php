<?php

use App\Enums\Delivery\DeliveryOrigin;
use App\Enums\Delivery\OutboxKind;
use App\Events\Delivery\DeliveryDue;
use App\Exceptions\Delivery\SendDeferred;
use App\Exceptions\Delivery\SendFailed;
use App\Exceptions\Sources\LegacyBusy;
use App\Exceptions\Sources\LegacyContractError;
use App\Jobs\Listings\ResolveListingRef;
use App\Jobs\Radar\DeliverRadarItems;
use App\Models\BlockedAuthor;
use App\Models\HiddenListing;
use App\Models\ListingRef;
use App\Models\Radar;
use App\Models\RadarDelivery;
use App\Models\RadarOutboxItem;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Delivery\Contracts\RadarSender;
use App\Services\Delivery\DatabaseRadarOutbox;
use App\Services\Delivery\DeliveryPlanner;
use App\Services\Delivery\NullRadarSender;
use App\Services\Delivery\OutboxItem;
use App\Services\Listings\ListingPointer;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Sources\Legacy\LegacyListingSource;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeListingSource;
use Tests\Support\FakeRadarSender;
use Tests\Support\ListingArrays;
use Tests\Support\SimulatedQueryFailure;

/*
 * WP-46, step 5: `DeliverRadarItems` works off one user's due outbox items through the bound `RadarSender` — instant
 * items one card each, the held and digest items of one release time one digest — claiming each item right before its
 * send and marking it after. `SendFailed` fails or backs off the items of that send and the loop goes on;
 * `SendDeferred` defers them without an attempt, stops the loop and dispatches the job again after the delay. With the
 * null sender of this package it claims nothing. `DeliveryDue` dispatches it through `DispatchDeliveryOnDue`.
 */

beforeEach(function (): void {
    Date::setTestNow('2026-11-27 05:00:00');
    config(['radar.require_chat' => false, 'radar.matching_enabled' => true]);
    Queue::fake();
    $this->sender = FakeRadarSender::bind();
    $this->user = User::factory()->create();
    $this->radar = Radar::factory()->for($this->user)->create();
});

/** Runs the job of the user as a worker would, after the queue handed it over. */
function deliverRadarItems(int $userId): void
{
    app()->call([new DeliverRadarItems($userId), 'handle']);
}

/** @param  array<string, mixed>  $attributes */
function deliveryRow(Radar $radar, int $number, string $matchedAt, array $attributes = []): RadarOutboxItem
{
    return RadarOutboxItem::factory()->radar($radar)->create(['listing_number' => $number, 'matched_at' => $matchedAt, ...$attributes]);
}

/** @param  list<RadarOutboxItem>  $rows */
function heldRows(Radar $radar, array $numbers, string $releaseAt, OutboxKind $kind = OutboxKind::QuietHold): array
{
    return array_map(fn (int $number): RadarOutboxItem => deliveryRow($radar, $number, '2026-11-26 20:'.str_pad((string) ($number % 60), 2, '0', STR_PAD_LEFT).':00', ['kind' => $kind, 'release_at' => $releaseAt]), $numbers);
}

/** @param  list<RadarOutboxItem>  $rows */
function rowIds(array $rows): array
{
    return array_map(fn (RadarOutboxItem $row): int => $row->id, $rows);
}

it('is a job of the notifications queue that carries the user id and is unique until it is processed', function (): void {
    $job = new DeliverRadarItems($this->user->id);

    expect($job)->toBeInstanceOf(ShouldQueue::class)
        ->and($job)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)
        ->and($job)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($job->queue)->toBe('notifications')
        ->and($job->userId)->toBe($this->user->id)
        ->and($job->uniqueId())->toBe((string) $this->user->id)
        ->and($job->tries)->toBe(1)
        ->and($job->timeout)->toBeLessThan(60)
        ->and($job->uniqueFor)->toBeGreaterThan(0)
        ->and(serialize($job))->not->toContain('App\\Models\\User');
});

it('sends two instant items as two cards, in the order of their match, and marks them sent', function (): void {
    $later = deliveryRow($this->radar, 100001, '2026-11-27 04:50:00');
    $earlier = deliveryRow($this->radar, 100002, '2026-11-27 04:40:00');

    deliverRadarItems($this->user->id);

    expect($this->sender->sent())->toBe([
        ['card', $this->user->id, [$earlier->id]],
        ['card', $this->user->id, [$later->id]],
    ])
        ->and(RadarOutboxItem::query()->whereNull('sent_at')->count())->toBe(0)
        ->and(RadarDelivery::query()->orderBy('message_id')->pluck('listing_number')->all())->toBe([100002, 100001])
        ->and(RadarDelivery::query()->pluck('chat_id')->unique()->all())->toBe([FakeRadarSender::CHAT_BASE + $this->user->id])
        ->and(RadarDelivery::query()->pluck('origin')->unique()->all())->toBe([DeliveryOrigin::Instant]);
});

it('sends the three held items of one release time as one digest with the three items', function (): void {
    $rows = heldRows($this->radar, [100001, 100002, 100003], '2026-11-27 03:00:00');

    deliverRadarItems($this->user->id);

    expect($this->sender->sent())->toBe([['digest', $this->user->id, rowIds($rows)]])
        ->and(RadarOutboxItem::query()->whereNotNull('sent_at')->count())->toBe(3)
        ->and(RadarDelivery::query()->pluck('message_id')->unique()->count())->toBe(1)
        ->and(RadarDelivery::query()->pluck('origin')->unique()->all())->toBe([DeliveryOrigin::Digest]);
});

it('sends one digest per release time, held and digest items together, and the cards between them in the order of their match', function (): void {
    $night = heldRows($this->radar, [100001, 100002], '2026-11-27 03:00:00');
    $nightDigest = deliveryRow($this->radar, 100003, '2026-11-26 20:50:00', ['kind' => OutboxKind::Digest, 'release_at' => '2026-11-27 03:00:00']);
    $card = deliveryRow($this->radar, 100004, '2026-11-27 03:30:00');
    $morning = deliveryRow($this->radar, 100005, '2026-11-27 03:40:00', ['kind' => OutboxKind::Digest, 'release_at' => '2026-11-27 04:00:00']);

    deliverRadarItems($this->user->id);

    expect($this->sender->sent())->toBe([
        ['digest', $this->user->id, [...rowIds($night), $nightDigest->id]],
        ['card', $this->user->id, [$card->id]],
        ['digest', $this->user->id, [$morning->id]],
    ]);
});

it('leaves an ineligible item out of its digest and fails it as ineligible', function (): void {
    $rows = heldRows($this->radar, [100001, 100002, 100003], '2026-11-27 03:00:00');
    HiddenListing::factory()->create(['user_id' => $this->user->id, 'listing_number' => 100002]);

    deliverRadarItems($this->user->id);

    expect($this->sender->sent())->toBe([['digest', $this->user->id, [$rows[0]->id, $rows[2]->id]]])
        ->and($rows[1]->fresh()?->fail_reason)->toBe('ineligible');
});

it('sends nothing for a send whose items are all refused', function (): void {
    deliveryRow($this->radar, 100001, '2026-11-27 04:50:00');
    HiddenListing::factory()->create(['user_id' => $this->user->id, 'listing_number' => 100001]);

    deliverRadarItems($this->user->id);

    expect($this->sender->calls)->toBe([]);
});

it('backs off a transient failure and goes on with the next item', function (): void {
    $first = deliveryRow($this->radar, 100001, '2026-11-27 04:40:00');
    $second = deliveryRow($this->radar, 100002, '2026-11-27 04:50:00');
    $this->sender->failNext(new SendFailed('timeout', permanent: false));

    deliverRadarItems($this->user->id);

    expect($first->fresh()?->attempts)->toBe(1)
        ->and($first->fresh()?->release_at?->toDateTimeString())->toBe('2026-11-27 05:01:00')
        ->and($first->fresh()?->sent_at)->toBeNull()
        ->and($first->fresh()?->failed_at)->toBeNull()
        ->and($second->fresh()?->sent_at)->not->toBeNull()
        ->and($this->sender->sent())->toBe([['card', $this->user->id, [$second->id]]])
        ->and(RadarDelivery::query()->pluck('listing_number')->all())->toBe([100002]);
});

it('fails a permanent failure and goes on with the next item', function (): void {
    $first = deliveryRow($this->radar, 100001, '2026-11-27 04:40:00');
    $second = deliveryRow($this->radar, 100002, '2026-11-27 04:50:00');
    $this->sender->failNext(new SendFailed('bot_blocked', permanent: true));

    deliverRadarItems($this->user->id);

    expect($first->fresh()?->failed_at)->not->toBeNull()
        ->and($first->fresh()?->fail_reason)->toBe('bot_blocked')
        ->and($second->fresh()?->sent_at)->not->toBeNull()
        ->and(RadarDelivery::query()->pluck('listing_number')->all())->toBe([100002]);
});

it('fails or backs off every item of a digest whose send failed', function (bool $permanent): void {
    heldRows($this->radar, [100001, 100002, 100003], '2026-11-27 03:00:00');
    $this->sender->failNext(new SendFailed('server_error', $permanent));

    deliverRadarItems($this->user->id);

    expect(RadarOutboxItem::query()->pluck('attempts')->all())->toBe([1, 1, 1])
        ->and(RadarOutboxItem::query()->whereNotNull('failed_at')->count())->toBe($permanent ? 3 : 0)
        ->and(RadarOutboxItem::query()->whereNotNull('sent_at')->count())->toBe(0)
        ->and(RadarDelivery::query()->count())->toBe(0);
})->with(['transient' => false, 'permanent' => true]);

it('defers a card on SendDeferred without an attempt, stops for the user and runs again after the delay', function (): void {
    $first = deliveryRow($this->radar, 100001, '2026-11-27 04:40:00');
    $second = deliveryRow($this->radar, 100002, '2026-11-27 04:50:00');
    $this->sender->failNext(new SendDeferred(30));

    deliverRadarItems($this->user->id);

    expect($first->fresh()?->release_at?->toDateTimeString())->toBe('2026-11-27 05:00:30')
        ->and($first->fresh()?->attempts)->toBe(0)
        ->and($first->fresh()?->claimed_at)->toBeNull()
        ->and($first->fresh()?->failed_at)->toBeNull()
        ->and($second->fresh()?->claimed_at)->toBeNull()
        ->and($second->fresh()?->sent_at)->toBeNull()
        ->and(count($this->sender->calls))->toBe(1)
        ->and(RadarDelivery::query()->count())->toBe(0);
    Queue::assertPushedOn('notifications', DeliverRadarItems::class, fn (DeliverRadarItems $job): bool => $job->userId === $this->user->id && $job->delay === 30);
});

it('defers every item of a digest group on SendDeferred', function (): void {
    heldRows($this->radar, [100001, 100002, 100003], '2026-11-27 03:00:00');
    $this->sender->failNext(new SendDeferred(120, 'flood_wait'));

    deliverRadarItems($this->user->id);

    expect(RadarOutboxItem::query()->pluck('release_at')->map(fn ($at): string => $at->toDateTimeString())->unique()->all())->toBe(['2026-11-27 05:02:00'])
        ->and(RadarOutboxItem::query()->pluck('attempts')->all())->toBe([0, 0, 0])
        ->and(RadarOutboxItem::query()->whereNotNull('claimed_at')->count())->toBe(0)
        ->and(RadarDelivery::query()->count())->toBe(0);
    Queue::assertPushed(DeliverRadarItems::class, fn (DeliverRadarItems $job): bool => $job->delay === 120);
});

it('gives every item of a failed or deferred digest group one release time, though its marks straddle a second', function (Closure $failure, int $seconds): void {
    heldRows($this->radar, [100001, 100002, 100003], '2026-11-27 03:00:00');
    $this->sender->failNext($failure());
    $start = CarbonImmutable::parse('2026-11-27 05:00:00.700', 'UTC');
    $reads = 0;
    Date::setTestNow(function () use ($start, &$reads): CarbonImmutable {
        return $start->addMilliseconds(600 * $reads++);
    });

    deliverRadarItems($this->user->id);
    Date::setTestNow('2026-11-27 06:00:00');

    $releases = RadarOutboxItem::query()->pluck('release_at')->map(fn (CarbonImmutable $at): string => $at->toDateTimeString())->unique()->values()->all();

    expect($reads)->toBeGreaterThan(3)
        ->and($releases)->toHaveCount(1)
        ->and($releases[0] >= $start->addSeconds($seconds)->startOfSecond()->toDateTimeString())->toBeTrue()
        ->and($releases[0] <= $start->addMilliseconds(600 * $reads)->addSeconds($seconds)->toDateTimeString())->toBeTrue()
        ->and(RadarOutboxItem::query()->whereNotNull('claimed_at')->count())->toBe(0);
})->with([
    'a transient failure, one minute later' => [fn (): SendFailed => new SendFailed('server_error', permanent: false), 60],
    'a deferral by 30 s' => [fn (): SendFailed => new SendDeferred(30), 30],
]);

it('sends an item at most once when the sender breaks after the message may have left: an unknown outcome, the ledger kept', function (): void {
    $row = deliveryRow($this->radar, 100001, '2026-11-27 04:59:00');
    $runs = 0;

    foreach (range(1, 6) as $run) {
        $this->sender->failNext(new RuntimeException('the answer could not be read after Telegram took the message'));

        try {
            deliverRadarItems($this->user->id);
        } catch (RuntimeException) {
            $runs++;
        }

        Date::setTestNow(now()->addSeconds(301));
    }

    expect(count($this->sender->calls))->toBe(1)
        ->and($runs)->toBe(1)
        ->and($row->fresh()?->fail_reason)->toBe('unknown_outcome')
        ->and($row->fresh()?->failed_at)->not->toBeNull()
        ->and(RadarDelivery::query()->where('user_id', $this->user->id)->pluck('listing_number')->all())->toBe([100001]);
});

it('marks every item of a digest as a send under way before the call, and fails each as an unknown outcome when it breaks', function (): void {
    $rows = heldRows($this->radar, [100001, 100002, 100003], '2026-11-27 04:00:00');
    $this->sender->failNext(new RuntimeException('broken'));

    expect(fn () => deliverRadarItems($this->user->id))->toThrow(RuntimeException::class);

    foreach ($rows as $row) {
        expect($row->fresh()?->sending_at?->toDateTimeString())->toBe('2026-11-27 05:00:00')
            ->and($row->fresh()?->fail_reason)->toBe('unknown_outcome');
    }

    expect(RadarDelivery::query()->count())->toBe(3);
});

it('sends nothing inside quiet hours when a back-off or a late run reaches them, and the held items leave as one digest at their end', function (): void {
    UserSetting::factory()->for($this->user)->create(['quiet_start' => '23:00:00', 'quiet_end' => '08:00:00', 'digest_hours' => [9]]);
    $backedOff = deliveryRow($this->radar, 100001, '2026-11-27 17:58:00', ['release_at' => '2026-11-27 17:58:00']);
    $this->sender->failNext(new SendFailed('timeout', false))->failNext(new SendFailed('timeout', false));

    foreach (['2026-11-27 17:58:00', '2026-11-27 17:59:00', '2026-11-27 18:04:00'] as $at) {
        Date::setTestNow($at);
        deliverRadarItems($this->user->id);
    }

    $late = deliveryRow($this->radar, 100002, '2026-11-27 17:59:30', ['release_at' => '2026-11-27 17:59:30']);
    Date::setTestNow('2026-11-27 18:02:00');
    deliverRadarItems($this->user->id);

    expect($this->sender->sent())->toBe([])
        ->and($backedOff->fresh()?->kind)->toBe(OutboxKind::QuietHold)
        ->and($late->fresh()?->kind)->toBe(OutboxKind::QuietHold);

    Date::setTestNow('2026-11-28 03:00:00');
    deliverRadarItems($this->user->id);

    expect($this->sender->sent())->toBe([['digest', $this->user->id, [$backedOff->id, $late->id]]]);
});

it('sends at most 20 messages in one run and runs again a second later for the rest', function (): void {
    $rows = array_map(fn (int $n): RadarOutboxItem => deliveryRow($this->radar, 100000 + $n, '2026-11-27 04:'.str_pad((string) $n, 2, '0', STR_PAD_LEFT).':00'), range(1, 21));

    deliverRadarItems($this->user->id);

    expect($this->sender->sent())->toHaveCount(20)
        ->and($rows[20]->fresh()?->sent_at)->toBeNull();
    Queue::assertPushedOn('notifications', DeliverRadarItems::class, fn (DeliverRadarItems $job): bool => $job->userId === $this->user->id && $job->delay === 1);

    deliverRadarItems($this->user->id);

    expect($this->sender->sent())->toHaveCount(21)
        ->and($rows[20]->fresh()?->sent_at)->not->toBeNull();
    Queue::assertPushed(DeliverRadarItems::class, 1);
});

it('starts no send after 30 s of its run and runs again a second later for the rest', function (): void {
    $rows = array_map(fn (int $n): RadarOutboxItem => deliveryRow($this->radar, 100000 + $n, '2026-11-27 04:'.str_pad((string) $n, 2, '0', STR_PAD_LEFT).':00'), range(1, 5));
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with($query->sql, 'update "radar_outbox" set "sent_at"')) {
            Date::setTestNow(now()->addSeconds(11));
        }
    });

    deliverRadarItems($this->user->id);

    expect($this->sender->sent())->toBe(array_map(fn (RadarOutboxItem $row): array => ['card', $this->user->id, [$row->id]], array_slice($rows, 0, 3)))
        ->and($rows[3]->fresh()?->claimed_at)->toBeNull();
    Queue::assertPushedOn('notifications', DeliverRadarItems::class, fn (DeliverRadarItems $job): bool => $job->userId === $this->user->id && $job->delay === 1);
});

it('puts at most 50 items in one digest; the rest of the slot leave in the next run, a second later', function (): void {
    $rows = array_map(fn (int $n): RadarOutboxItem => deliveryRow($this->radar, 100000 + $n, CarbonImmutable::parse('2026-11-26 20:00:00')->addSeconds($n)->toDateTimeString(), [
        'kind' => OutboxKind::QuietHold, 'release_at' => '2026-11-27 04:00:00',
    ]), range(1, 51));

    deliverRadarItems($this->user->id);

    expect($this->sender->sent())->toBe([['digest', $this->user->id, array_slice(rowIds($rows), 0, 50)]])
        ->and($rows[50]->fresh()?->claimed_at)->toBeNull()
        ->and($rows[50]->fresh()?->release_at->toDateTimeString())->toBe('2026-11-27 04:00:00');
    Queue::assertPushed(DeliverRadarItems::class, fn (DeliverRadarItems $job): bool => $job->delay === 1);

    deliverRadarItems($this->user->id);

    expect($this->sender->sent()[1] ?? null)->toBe(['digest', $this->user->id, [$rows[50]->id]]);
});

it('reads the send budget of a run from delivery.sends_per_run', function (): void {
    config(['delivery.sends_per_run' => 2]);
    $rows = array_map(fn (int $n): RadarOutboxItem => deliveryRow($this->radar, 100000 + $n, '2026-11-27 04:'.str_pad((string) $n, 2, '0', STR_PAD_LEFT).':00'), range(1, 3));

    deliverRadarItems($this->user->id);

    expect($this->sender->sent())->toBe([['card', $this->user->id, [$rows[0]->id]], ['card', $this->user->id, [$rows[1]->id]]])
        ->and($rows[2]->fresh()?->claimed_at)->toBeNull();
    Queue::assertPushed(DeliverRadarItems::class, fn (DeliverRadarItems $job): bool => $job->delay === 1);
});

it('reads the most items of one digest from delivery.digest_max_items', function (): void {
    config(['delivery.digest_max_items' => 3]);
    $rows = heldRows($this->radar, [100001, 100002, 100003, 100004], '2026-11-27 04:00:00');

    deliverRadarItems($this->user->id);

    expect($this->sender->sent())->toBe([['digest', $this->user->id, array_slice(rowIds($rows), 0, 3)]])
        ->and($rows[3]->fresh()?->claimed_at)->toBeNull();
    Queue::assertPushed(DeliverRadarItems::class, fn (DeliverRadarItems $job): bool => $job->delay === 1);
});

it('gives every item of a digest group that its claims move one release time, though the claims straddle a second', function (): void {
    config(['access.mode' => 'private']);
    $rows = heldRows($this->radar, [100001, 100002, 100003], '2026-11-27 04:00:00');
    $moved = false;
    DB::listen(function (QueryExecuted $query) use (&$moved): void {
        if (! $moved && str_starts_with($query->sql, 'update "radar_outbox"')) {
            $moved = true;
            Date::setTestNow(now()->addSecond());
        }
    });

    deliverRadarItems($this->user->id);

    expect($this->sender->calls)->toBe([])
        ->and(array_values(array_unique(array_map(fn (RadarOutboxItem $row): ?string => $row->fresh()?->release_at->toDateTimeString(), $rows))))->toBe(['2026-11-27 05:15:00']);
});

it('sends nothing of a send whose claims another run took over once they went stale (at most once, DEC-114)', function (): void {
    $rows = heldRows($this->radar, [100001, 100002], '2026-11-27 04:00:00');
    $reclaimed = false;
    DB::listen(function (QueryExecuted $query) use (&$reclaimed, $rows): void {
        if (! $reclaimed && str_starts_with($query->sql, 'update "radar_outbox" set "claimed_at"') && in_array($rows[1]->id, $query->bindings, true)) {
            $reclaimed = true;
            Date::setTestNow('2026-11-27 05:05:01');

            foreach ($rows as $row) {
                app(DatabaseRadarOutbox::class)->claim(OutboxItem::fromModel($row->fresh() ?? $row), CarbonImmutable::now());
            }
        }
    });

    deliverRadarItems($this->user->id);

    expect($reclaimed)->toBeTrue()
        ->and($this->sender->calls)->toBe([])
        ->and(RadarOutboxItem::query()->pluck('claimed_at')->map(fn (CarbonImmutable $at): string => $at->toDateTimeString())->unique()->values()->all())->toBe(['2026-11-27 05:05:01'])
        ->and(RadarOutboxItem::query()->whereNotNull('sending_at')->count())->toBe(0)
        ->and(RadarDelivery::query()->count())->toBe(2);
});

it('ends its run without a failed job and runs again 5 s later when a claim waits past the lock timeout, the send\'s claims given back', function (): void {
    $rows = heldRows($this->radar, [100001, 100002], '2026-11-27 04:00:00');
    $card = deliveryRow($this->radar, 100003, '2026-11-27 04:59:00');
    Log::spy();
    DB::listen(function (QueryExecuted $query) use ($rows): void {
        if (str_starts_with($query->sql, 'select * from "radar_outbox" where "radar_outbox"."id" = ?') && $query->bindings === [$rows[1]->id]) {
            throw SimulatedQueryFailure::of('55P03');
        }
    });

    deliverRadarItems($this->user->id);

    expect($this->sender->calls)->toBe([])
        ->and(RadarOutboxItem::query()->whereNotNull('claimed_at')->count())->toBe(0)
        ->and(RadarOutboxItem::query()->whereNotNull('failed_at')->count())->toBe(0)
        ->and($card->fresh()?->release_at->toDateTimeString())->toBe('2026-11-27 04:59:00')
        ->and(RadarDelivery::query()->count())->toBe(0);
    Queue::assertPushedOn('notifications', DeliverRadarItems::class, fn (DeliverRadarItems $job): bool => $job->userId === $this->user->id && $job->delay === 5);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === ['user' => $this->user->id, 'item' => $rows[1]->id]);
});

it('sends nothing and runs again 5 s later while another run of the user holds the user\'s delivery lock', function (): void {
    $row = deliveryRow($this->radar, 100001, '2026-11-27 04:59:00');
    $other = Cache::lock('radar:deliver:'.$this->user->id, 60);
    expect($other->get())->toBeTrue();

    deliverRadarItems($this->user->id);

    expect($this->sender->calls)->toBe([])
        ->and($row->fresh()?->claimed_at)->toBeNull();
    Queue::assertPushedOn('notifications', DeliverRadarItems::class, fn (DeliverRadarItems $job): bool => $job->userId === $this->user->id && $job->delay === 5);

    $other->release();
    deliverRadarItems($this->user->id);

    expect($this->sender->sent())->toBe([['card', $this->user->id, [$row->id]]]);
});

it('holds the user\'s delivery lock while it runs and releases it when done', function (): void {
    deliveryRow($this->radar, 100001, '2026-11-27 04:59:00');
    $key = 'radar:deliver:'.$this->user->id;
    $heldDuringRun = null;
    DB::listen(function (QueryExecuted $query) use (&$heldDuringRun, $key): void {
        if ($heldDuringRun === null && str_starts_with($query->sql, 'update "radar_outbox" set "claimed_at"')) {
            $probe = Cache::lock($key, 1);
            $heldDuringRun = ! $probe->get();

            if (! $heldDuringRun) {
                $probe->release();
            }
        }
    });

    deliverRadarItems($this->user->id);

    $after = Cache::lock($key, 1);

    expect($heldDuringRun)->toBeTrue()
        ->and($after->get())->toBeTrue()
        ->and($this->sender->sent())->toHaveCount(1);
    $after->release();
});

/**
 * Points the card feature at a fake legacy source for a user who blocked an author: `$answer` decides each read by the
 * number — a throwable, or the author key the read files in `listing_refs`, as the legacy driver does (null: a card
 * without an author, filed without a key). The fake caches nothing, so every read reaches it.
 *
 * @param  Closure(int): (Throwable|string|null)  $answer
 */
function deliveryCards(User $user, Closure $answer): FakeListingSource
{
    BlockedAuthor::factory()->create(['user_id' => $user->id, 'author_key' => 'phone:'.str_repeat('a', 32)]);
    $source = new FakeListingSource;
    app()->instance(LegacyListingSource::class, $source);
    $features = config('sources.features');
    $features['source.listings.card']['default'] = ['*' => 'legacy'];
    config(['sources.features' => $features]);
    $source->details = function (int $number) use ($answer): ListingDetails {
        $result = $answer($number);

        if ($result instanceof Throwable) {
            throw $result;
        }

        ListingRef::factory()->create(['listing_number' => $number, 'author_key' => $result, 'author_kind' => $result === null ? null : 'phone']);

        return ListingDetails::fromArray(ListingArrays::details(['number' => $number]));
    };

    return $source;
}

it('postpones the whole digest from one moment while a card of it cannot be read now, so the slot leaves as one digest', function (): void {
    $reads = [];
    deliveryCards($this->user, function (int $number) use (&$reads): Throwable|string {
        $minute = now()->format('H:i');
        $reads[$minute] = ($reads[$minute] ?? 0) + 1;

        return $reads[$minute] > 2 ? new LegacyBusy : 'phone:'.str_repeat('c', 32);
    });
    $rows = heldRows($this->radar, [100001, 100002, 100003, 100004, 100005], '2026-11-27 03:00:00');

    foreach (['05:00:00', '05:01:00', '05:02:00'] as $at) {
        Date::setTestNow('2026-11-27 '.$at);
        deliverRadarItems($this->user->id);
    }

    expect($this->sender->sent())->toBe([['digest', $this->user->id, rowIds($rows)]])
        ->and(RadarOutboxItem::query()->pluck('author_checks')->unique()->all())->toBe([0]);
});

it('reads no card again whose listing a read filed already, without an author, so a waiting digest is not starved', function (): void {
    $reads = [];
    $source = deliveryCards($this->user, function (int $number) use (&$reads): ?Throwable {
        $minute = now()->format('H:i');
        $reads[$minute] = ($reads[$minute] ?? 0) + 1;

        return $reads[$minute] > 2 ? new LegacyBusy : null;
    });
    $rows = heldRows($this->radar, [100001, 100002, 100003, 100004, 100005], '2026-11-27 03:00:00');

    foreach (['05:00:00', '05:01:00', '05:02:00'] as $at) {
        Date::setTestNow('2026-11-27 '.$at);
        deliverRadarItems($this->user->id);
    }

    expect($this->sender->sent())->toBe([['digest', $this->user->id, rowIds($rows)]])
        ->and(array_map(fn (array $call): int => $call[1], $source->callsOf('details')))->toBe([100001, 100002, 100003, 100003, 100004, 100005, 100005]);
});

it('fails as author_unchecked the one item of a digest whose card keeps failing for a reason of its own, and sends the rest as one digest', function (): void {
    deliveryCards($this->user, fn (int $number): Throwable|string => $number === 100002 ? LegacyContractError::key('/ads/{id}', 'author') : 'phone:'.str_repeat('c', 32));
    $rows = heldRows($this->radar, [100001, 100002, 100003], '2026-11-27 03:00:00');

    foreach (range(0, 9) as $minute) {
        Date::setTestNow(CarbonImmutable::parse('2026-11-27 05:00:00')->addMinutes($minute));
        deliverRadarItems($this->user->id);
    }

    expect($this->sender->sent())->toBe([['digest', $this->user->id, [$rows[0]->id, $rows[2]->id]]])
        ->and($rows[1]->fresh()?->fail_reason)->toBe('author_unchecked');
});

it('fails no job when a card read throws anything else, and the items after it leave', function (): void {
    deliveryCards($this->user, fn (int $number): Throwable|string => $number === 100002 ? new LogicException('A full card files its contact.') : 'phone:'.str_repeat('c', 32));
    $first = deliveryRow($this->radar, 100001, '2026-11-27 04:57:00');
    $poison = deliveryRow($this->radar, 100002, '2026-11-27 04:58:00');
    $after = deliveryRow($this->radar, 100003, '2026-11-27 04:59:00');

    foreach (['05:00:00', '05:01:00', '05:06:00', '05:12:00'] as $at) {
        Date::setTestNow('2026-11-27 '.$at);
        deliverRadarItems($this->user->id);
    }

    expect($this->sender->sent())->toBe([['card', $this->user->id, [$first->id]], ['card', $this->user->id, [$after->id]]])
        ->and($poison->fresh()?->failed_at)->toBeNull()
        ->and($poison->fresh()?->claimed_at)->toBeNull()
        ->and($poison->fresh()?->author_checks)->toBe(4);
});

it('claims nothing while matching is off, so the items wait untouched', function (): void {
    config(['radar.matching_enabled' => false]);
    $row = deliveryRow($this->radar, 100001, '2026-11-27 04:59:00');
    $before = $row->fresh()?->toArray();

    deliverRadarItems($this->user->id);

    expect($this->sender->calls)->toBe([])
        ->and($row->fresh()?->toArray())->toBe($before)
        ->and(RadarDelivery::query()->count())->toBe(0);
});

it('claims nothing while the null sender is bound', function (): void {
    app()->instance(RadarSender::class, new NullRadarSender);
    $row = deliveryRow($this->radar, 100001, '2026-11-27 04:40:00');
    $before = $row->fresh()?->toArray();

    deliverRadarItems($this->user->id);

    expect($row->fresh()?->toArray())->toBe($before)
        ->and(RadarDelivery::query()->count())->toBe(0);
});

it('stops when the user is gone', function (): void {
    deliverRadarItems($this->user->id + 1000);

    expect($this->sender->calls)->toBe([]);
});

it('sends only the items of its own user', function (): void {
    $other = Radar::factory()->create();
    deliveryRow($other, 100001, '2026-11-27 04:40:00');

    deliverRadarItems($this->user->id);

    expect($this->sender->calls)->toBe([]);
});

it('answers DeliveryDue with the delivery job of the user, once while one is waiting', function (): void {
    DeliveryDue::dispatch($this->user->id);
    DeliveryDue::dispatch($this->user->id);

    Queue::assertPushedOn('notifications', DeliverRadarItems::class, fn (DeliverRadarItems $job): bool => $job->userId === $this->user->id);
    Queue::assertPushed(DeliverRadarItems::class, 1);
});

it('delivers a planned instant match through DeliveryDue, the queue and the sender', function (): void {
    Queue::fake([ResolveListingRef::class]);
    UserSetting::factory()->for($this->user)->create(['quiet_start' => null, 'quiet_end' => null]);

    $row = app(DeliveryPlanner::class)->plan($this->user, $this->radar, new ListingPointer(100001, 'kvartiry_tashkent', 501), now());

    expect($this->sender->sent())->toBe([['card', $this->user->id, [$row?->id]]])
        ->and($row?->fresh()?->sent_at)->not->toBeNull();
});
