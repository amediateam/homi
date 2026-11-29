<?php

use App\Enums\AccessReason;
use App\Enums\ListingSort;
use App\Enums\RadarMode;
use App\Events\Delivery\DeliveryDue;
use App\Exceptions\AccessDenied;
use App\Exceptions\Sources\SourceUnavailable;
use App\Jobs\Radar\PollFilterSet;
use App\Models\Radar;
use App\Models\RadarFilterSet;
use App\Models\RadarOutboxItem;
use App\Models\UserSetting;
use App\Services\Delivery\FilterSetRegistry;
use App\Services\Radar\RadarService;
use App\Services\Search\ListingQuery;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Legacy\LegacyLimiter;
use App\Services\Sources\Legacy\LegacyListingSource;
use App\Services\Sources\SourceContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeListingSource;
use Tests\Support\FilterArrays;
use Tests\Support\SimulatedQueryFailure;

/*
 * WP-46, step 6 (`25` §5): `PollFilterSet` reads the first feed page of one filter set by `new`, without a user, and
 * compares it with the ring of the newest numbers the set has seen. The first poll only remembers the page (the past is
 * the starter's, WP-45); a later one fans the unseen numbers out, oldest first, reading the next page while a whole
 * page is new, up to `radar.poll_max_pages`, and puts them at the head of the ring, cut to `radar.seen_ring`. An
 * unavailable source backs the set off — `failures` + 1, the next poll after `interval × 2^failures`, at most an hour —
 * and the job does not fail. It never reads the stub driver (RK-27). The fake source stands in for the legacy driver.
 */

beforeEach(function (): void {
    Date::setTestNow('2026-11-27 05:00:00');
    Event::fake([DeliveryDue::class]);
    config(['radar.matching_enabled' => true, 'radar.require_chat' => false, 'legacy.fake' => false]);
    $this->source = new FakeListingSource;
    app()->instance(LegacyListingSource::class, $this->source);
    $features = config('sources.features');
    $features['source.listings.feed']['default'] = ['*' => 'legacy'];
    config(['sources.features' => $features]);
    $this->radar = Radar::factory()->filters(['price_max' => 700, 'posted_days' => 3])->create();
    $this->set = RadarFilterSet::factory()->filters(['price_max' => 700])->create(['next_poll_at' => '2026-11-27 05:05:12']);
});

/** Runs the poll of the set as a worker would, after the queue handed it over. */
function pollSet(RadarFilterSet $set): void
{
    app()->call([new PollFilterSet($set->key), 'handle']);
}

/** @param  list<int>  $seen  newest first */
function baselined(RadarFilterSet $set, array $seen): RadarFilterSet
{
    $set->forceFill(['seen_numbers' => $seen, 'baseline_at' => '2026-11-27 04:00:00', 'last_polled_at' => '2026-11-27 04:55:00'])->save();

    return $set;
}

/** @return list<int> the listing numbers of the outbox, in the order they were planned */
function plannedNumbers(): array
{
    return RadarOutboxItem::query()->orderBy('id')->pluck('listing_number')->map(fn (mixed $number): int => (int) $number)->all();
}

/**
 * A feed page item posted at the time (`posted.at`, ISO 8601), or with no time (null).
 *
 * @return array<string, mixed>
 */
function postedAt(?string $at): array
{
    return ['posted' => ['label' => 'Опубликовано', 'when' => 'сегодня', 'at' => $at]];
}

it('is a job of the radar queue that carries the set key, unique per key for 300 s, with one try and 60 s', function (): void {
    $job = new PollFilterSet($this->set->key);

    expect($job)->toBeInstanceOf(ShouldQueue::class)
        ->and($job)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($job)->not->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)
        ->and($job->queue)->toBe('radar')
        ->and($job->uniqueId())->toBe($this->set->key)
        ->and($job->uniqueFor)->toBe(300)
        ->and([$job->tries, $job->timeout])->toBe([1, 60])
        ->and(serialize($job))->not->toContain('RadarFilterSet');
});

it('baselines on the first poll: remembers the page as seen and plans nothing', function (): void {
    $this->source->withPages([100003, 100002, 100001]);

    pollSet($this->set);

    $set = $this->set->fresh();
    [[, $query, $context]] = $this->source->callsOf('feed');
    expect($set?->seen_numbers)->toBe([100003, 100002, 100001])
        ->and($set?->baseline_at?->toDateTimeString())->toBe('2026-11-27 05:00:00')
        ->and($set?->last_polled_at?->toDateTimeString())->toBe('2026-11-27 05:00:00')
        ->and($set?->failures)->toBe(0)
        ->and(RadarOutboxItem::query()->count())->toBe(0)
        ->and($query)->toBeInstanceOf(ListingQuery::class)
        ->and([$query->sort, $query->cursor, $query->limit])->toBe([ListingSort::New, null, 20])
        ->and($query->filters->toArray())->toBe($this->set->filters)
        ->and($context)->toBeInstanceOf(SourceContext::class)
        ->and([$context->user, $context->scenario, $context->foreground, $context->locale])->toBe([null, null, false, 'ru']);
});

it('plans only the unseen numbers of a later poll, oldest first, and puts them at the head of the ring', function (): void {
    baselined($this->set, [100003, 100002, 100001]);
    $this->source->withPages([100005, 100004, 100003, 100002, 100001]);

    pollSet($this->set);

    expect(plannedNumbers())->toBe([100004, 100005])
        ->and($this->set->fresh()?->seen_numbers)->toBe([100005, 100004, 100003, 100002, 100001])
        ->and($this->set->fresh()?->baseline_at?->toDateTimeString())->toBe('2026-11-27 04:00:00')
        ->and($this->set->fresh()?->last_polled_at?->toDateTimeString())->toBe('2026-11-27 05:00:00')
        ->and($this->set->fresh()?->next_poll_at->toDateTimeString())->toBe('2026-11-27 05:05:12')
        ->and(count($this->source->callsOf('feed')))->toBe(1);
});

it('reads the next page while every number of a page is new, up to three pages', function (): void {
    baselined($this->set, [100001]);
    $this->source->withPages([100010, 100009, 100008], [100007, 100006, 100005], [100004, 100003, 100002], [100001]);

    pollSet($this->set);

    expect(array_map(fn (array $call): ?string => $call[1]->cursor, $this->source->callsOf('feed')))->toBe([null, 'page:1', 'page:2'])
        ->and(plannedNumbers())->toBe([100002, 100003, 100004, 100005, 100006, 100007, 100008, 100009, 100010])
        ->and($this->set->fresh()?->seen_numbers)->toBe([100010, 100009, 100008, 100007, 100006, 100005, 100004, 100003, 100002, 100001]);
});

it('stops at the first page that holds a seen number', function (): void {
    baselined($this->set, [100004]);
    $this->source->withPages([100007, 100006], [100005, 100004], [100003]);

    pollSet($this->set);

    expect(count($this->source->callsOf('feed')))->toBe(2)
        ->and(plannedNumbers())->toBe([100005, 100006, 100007]);
});

it('cuts the ring to the newest 200 numbers', function (): void {
    baselined($this->set, range(100200, 100001, -1));
    $this->source->withPages([100203, 100202, 100201, 100200]);

    pollSet($this->set);

    $ring = $this->set->fresh()?->seen_numbers ?? [];
    expect($ring)->toHaveCount(200)
        ->and(array_slice($ring, 0, 4))->toBe([100203, 100202, 100201, 100200])
        ->and($ring[199])->toBe(100004)
        ->and(plannedNumbers())->toBe([100201, 100202, 100203]);
});

it('remembers the newest posting time of the baseline page as the set\'s watermark', function (): void {
    $this->source->withPages([100003 => postedAt('2026-11-27T04:50:00+00:00'), 100002 => postedAt(null), 100001 => postedAt('2026-11-27T09:40:00+05:00')]);

    pollSet($this->set);

    expect($this->set->fresh()?->watermark_at?->toDateTimeString())->toBe('2026-11-27 04:50:00');
});

it('takes no old listing for new when a withdrawn one lets it move up into page one', function (): void {
    $this->source->withPages([100005 => postedAt('2026-11-27T04:50:00+00:00'), 100004 => postedAt('2026-11-27T04:40:00+00:00'), 100003 => postedAt('2026-11-27T04:30:00+00:00')]);
    pollSet($this->set);
    expect($this->set->fresh()?->seen_numbers)->toBe([100005, 100004, 100003]);

    $this->source->withPages([
        100006 => postedAt('2026-11-27T04:58:00+00:00'),
        100005 => postedAt('2026-11-27T04:50:00+00:00'),
        100003 => postedAt('2026-11-27T04:30:00+00:00'),
        100002 => postedAt('2026-11-27T04:20:00+00:00'),
    ]);
    pollSet($this->set);

    expect(plannedNumbers())->toBe([100006])
        ->and($this->set->fresh()?->seen_numbers)->toBe([100006, 100005, 100004, 100003])
        ->and($this->set->fresh()?->watermark_at?->toDateTimeString())->toBe('2026-11-27 04:58:00');
});

it('takes a listing up to radar.watermark_tolerance older than the watermark, or one without a posting time, for new', function (?int $tolerance, string $inside, string $outside): void {
    if ($tolerance !== null) {
        config(['radar.watermark_tolerance' => $tolerance]);
    }

    baselined($this->set, [100001])->forceFill(['watermark_at' => '2026-11-27 04:50:00'])->save();
    $this->source->withPages([
        100005 => postedAt($inside),
        100004 => postedAt(null),
        100003 => postedAt($outside),
        100001 => postedAt('2026-11-27T04:10:00+00:00'),
    ]);

    pollSet($this->set);

    expect(plannedNumbers())->toBe([100004, 100005])
        ->and($this->set->fresh()?->seen_numbers)->toBe([100005, 100004, 100001])
        ->and($this->set->fresh()?->watermark_at?->toDateTimeString())->toBe('2026-11-27 04:50:00');
})->with([
    'the default, 30 minutes' => [null, '2026-11-27T04:20:01+00:00', '2026-11-27T04:19:59+00:00'],
    'a tolerance of 60 s' => [60, '2026-11-27T04:49:01+00:00', '2026-11-27T04:48:59+00:00'],
]);

it('matches a listing a late collector filed after a newer one, posted within the tolerance before the watermark', function (): void {
    baselined($this->set, [100001])->forceFill(['watermark_at' => '2026-11-27 04:58:00'])->save();
    $this->source->withPages([
        100003 => postedAt('2026-11-27T04:59:50Z'),
        100002 => postedAt('2026-11-27T04:56:30Z'),
        100001 => postedAt('2026-11-27T04:58:00Z'),
    ]);

    pollSet($this->set);

    expect(plannedNumbers())->toBe([100002, 100003]);
});

it('never moves the watermark more than five minutes past now, so a posting time in the future stops nothing after it', function (): void {
    baselined($this->set, [100001])->forceFill(['watermark_at' => '2026-11-27 04:50:00'])->save();
    $this->source->withPages([
        100002 => postedAt('2030-01-01T00:00:00Z'),
        100001 => postedAt('2026-11-27T04:50:00Z'),
    ]);
    pollSet($this->set);

    expect(plannedNumbers())->toBe([100002])
        ->and($this->set->fresh()?->watermark_at?->toDateTimeString())->toBe('2026-11-27 04:50:00');

    Date::setTestNow('2026-11-27 05:06:00');
    $this->source->withPages([
        100004 => postedAt('2026-11-27T05:10:00Z'),
        100003 => postedAt('2026-11-27T05:05:00Z'),
        100002 => postedAt('2030-01-01T00:00:00Z'),
    ]);
    pollSet($this->set);

    expect(plannedNumbers())->toBe([100002, 100003, 100004])
        ->and($this->set->fresh()?->watermark_at?->toDateTimeString())->toBe('2026-11-27 05:10:00');
});

it('takes no posting time more than five minutes ahead for the watermark of a baseline', function (): void {
    $this->source->withPages([100002 => postedAt('2030-01-01T00:00:00Z'), 100001 => postedAt('2026-11-27T04:50:00Z')]);

    pollSet($this->set);

    expect($this->set->fresh()?->watermark_at?->toDateTimeString())->toBe('2026-11-27 04:50:00');
});

it('reads no next page once a listing is older than the watermark, as once a number is seen', function (): void {
    baselined($this->set, [100001])->forceFill(['watermark_at' => '2026-11-27 04:50:00'])->save();
    $this->source->withPages([100003 => postedAt('2026-11-27T04:55:00+00:00'), 100002 => postedAt('2026-11-27T04:10:00+00:00')], [100001]);

    pollSet($this->set);

    expect(count($this->source->callsOf('feed')))->toBe(1)
        ->and(plannedNumbers())->toBe([100003]);
});

it('moves the watermark only when the poll is done, so a poll that died leaves the rest new for the next one', function (): void {
    baselined($this->set, [100001])->forceFill(['watermark_at' => '2026-11-27 04:40:00'])->save();
    $this->source->withPages([100003 => postedAt('2026-11-27T04:50:00+00:00'), 100002 => postedAt('2026-11-27T04:45:00+00:00'), 100001 => postedAt('2026-11-27T04:40:00+00:00')]);
    $reads = 0;
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        if (str_contains($query->sql, 'from "listing_refs"') && ++$reads === 2) {
            throw new RuntimeException('the worker died before the second listing');
        }
    });

    expect(fn () => pollSet($this->set))->toThrow(RuntimeException::class)
        ->and($this->set->fresh()?->watermark_at?->toDateTimeString())->toBe('2026-11-27 04:40:00')
        ->and($this->set->fresh()?->seen_numbers)->toBe([100002, 100001]);
});

it('baselines again a set whose radars were all switched on after it was last polled, though radar:poll moved it first', function (): void {
    Queue::fake([PollFilterSet::class]);
    $this->radar->forceFill(['active' => false, 'paused_at' => '2026-11-26 23:30:00', 'updated_at' => '2026-11-26 23:30:00'])->save();
    $this->set->forceFill(['seen_numbers' => [100001], 'baseline_at' => '2026-11-20 00:00:00', 'last_polled_at' => '2026-11-26 23:28:00', 'next_poll_at' => '2026-11-26 23:33:00'])->save();

    $this->radar->forceFill(['active' => true, 'paused_at' => null, 'activated_at' => '2026-11-27 05:00:00', 'updated_at' => '2026-11-27 05:00:00'])->save();
    $this->artisan('radar:poll')->assertSuccessful();
    app(FilterSetRegistry::class)->sync($this->radar->fresh() ?? $this->radar);
    $this->source->withPages([100060, 100059, 100058], [100057, 100056, 100055], [100054, 100053, 100052]);
    pollSet($this->set);

    expect(RadarOutboxItem::query()->count())->toBe(0)
        ->and($this->set->fresh()?->seen_numbers)->toBe([100060, 100059, 100058])
        ->and($this->set->fresh()?->baseline_at?->toDateTimeString())->toBe('2026-11-27 05:00:00')
        ->and(count($this->source->callsOf('feed')))->toBe(1);
});

it('keeps the ring of a set one of whose radars stayed active through the gap, though another was saved now', function (string $case): void {
    $this->radar->forceFill(['updated_at' => '2026-11-20 00:00:00'])->save();
    baselined($this->set, [100001])->forceFill(['last_polled_at' => '2026-11-27 04:40:00'])->save();

    if ($case === 'a second radar saved now') {
        Radar::factory()->filters(['price_max' => 700])->create(['created_at' => now(), 'updated_at' => now()]);
    }

    $this->source->withPages([100003, 100002, 100001]);
    pollSet($this->set);

    expect(plannedNumbers())->toHaveCount($case === 'a second radar saved now' ? 4 : 2)
        ->and($this->set->fresh()?->seen_numbers)->toBe([100003, 100002, 100001]);
})->with(['a second radar saved now', 'a set the budget starved']);

it('keeps the ring of a live set whose only radar was saved again within the interval, and catches a failing set up', function (array $state): void {
    $this->radar->forceFill(['updated_at' => '2026-11-27 04:58:00'])->save();
    baselined($this->set, [100001])->forceFill($state)->save();
    $this->source->withPages([100003, 100002, 100001]);

    pollSet($this->set);

    expect(plannedNumbers())->toBe([100002, 100003]);
})->with([
    'polled 5 minutes ago' => [['last_polled_at' => '2026-11-27 04:55:00']],
    'failing for an hour' => [['last_polled_at' => '2026-11-27 04:00:00', 'failures' => 4]],
]);

/**
 * Three whole pages of 20 listings, all posted after a watermark of the day before, newest first.
 *
 * @return list<array<int, array<string, mixed>>>
 */
function nightPages(): array
{
    $pages = [];

    foreach (range(0, 2) as $page) {
        $items = [];

        foreach (range(1, 20) as $i) {
            $items[200000 + $page * 20 + $i] = postedAt('2026-11-27T0'.(4 - $page).':'.str_pad((string) (60 - $i * 2), 2, '0', STR_PAD_LEFT).':00Z');
        }

        $pages[] = $items;
    }

    return $pages;
}

it('baselines again a set whose only radar was paused and is switched on again, whether or not the set was failing', function (int $failures): void {
    config(['radar.creation_enabled' => true]);
    $user = $this->radar->user;
    $service = app(RadarService::class);
    Date::setTestNow('2026-11-26 15:00:00');
    $service->setActive($user, $this->radar, false);
    $this->set->forceFill([
        'seen_numbers' => [100001], 'watermark_at' => '2026-11-26 05:00:00', 'baseline_at' => '2026-11-20 00:00:00',
        'last_polled_at' => '2026-11-26 05:00:00', 'failures' => $failures,
    ])->save();
    Date::setTestNow('2026-11-27 04:59:00');
    $service->setActive($user, $this->radar->fresh() ?? $this->radar, true);
    Date::setTestNow('2026-11-27 05:00:00');
    $this->source->withPages(...nightPages());

    pollSet($this->set);

    expect(plannedNumbers())->toBe([])
        ->and($this->set->fresh()?->baseline_at?->toDateTimeString())->toBe('2026-11-27 05:00:00')
        ->and($this->set->fresh()?->failures)->toBe(0);
})->with(['failing when it was paused' => 2, 'healthy when it was paused' => 0]);

it('baselines again an idle set that an active radar enters by new filters, since for that set the radar has just become active', function (): void {
    config(['radar.creation_enabled' => true]);
    $this->radar->forceFill(['active' => false, 'paused_at' => '2026-11-26 15:00:00'])->save();
    $mover = Radar::factory()->filters(['price_max' => 650])->create(['created_at' => '2026-11-01 00:00:00']);
    $this->set->forceFill(['seen_numbers' => [100001], 'watermark_at' => '2026-11-26 15:00:00', 'baseline_at' => '2026-11-20 00:00:00', 'last_polled_at' => '2026-11-26 15:00:00'])->save();
    Date::setTestNow('2026-11-27 04:59:00');
    app(RadarService::class)->update($mover->user, $mover, SearchFilters::fromNormalised(FilterArrays::defaults(['price_max' => 700])), null);
    Date::setTestNow('2026-11-27 05:00:00');
    $this->source->withPages([
        100004 => postedAt('2026-11-27T04:00:00Z'),
        100003 => postedAt('2026-11-27T03:00:00Z'),
        100001 => postedAt('2026-11-26T15:00:00Z'),
    ]);

    pollSet($this->set);

    expect(plannedNumbers())->toBe([])
        ->and($this->set->fresh()?->baseline_at?->toDateTimeString())->toBe('2026-11-27 05:00:00');
});

it('keeps the ring of a set backing off through an outage while its only radar is merely saved, and catches it up', function (Closure $save): void {
    config(['radar.creation_enabled' => true]);
    baselined($this->set, [100001])->forceFill(['last_polled_at' => '2026-11-27 04:00:00', 'failures' => 3])->save();
    Date::setTestNow('2026-11-27 04:59:00');
    $save(app(RadarService::class), $this->radar);
    Date::setTestNow('2026-11-27 05:00:00');
    $this->source->withPages([100003, 100002, 100001]);

    pollSet($this->set);

    expect(plannedNumbers())->toBe([100002, 100003])
        ->and($this->set->fresh()?->baseline_at?->toDateTimeString())->toBe('2026-11-27 04:00:00');
})->with([
    'its mode switched' => [fn (RadarService $service, Radar $radar) => $service->setMode($radar->user, $radar, RadarMode::Digest)],
    'its hidden listings shown again' => [fn (RadarService $service, Radar $radar) => $service->unhide($radar->user, $radar)],
]);

it('keeps the ring of a set the budget starved when its only radar is saved within the gap, and catches it up', function (): void {
    config(['radar.creation_enabled' => true]);
    baselined($this->set, [100001])->forceFill(['last_polled_at' => '2026-11-27 04:30:00'])->save();
    Date::setTestNow('2026-11-27 04:59:00');
    app(RadarService::class)->setMode($this->radar->user, $this->radar, RadarMode::Digest);
    Date::setTestNow('2026-11-27 05:00:00');
    $this->source->withPages([100003, 100002, 100001]);

    pollSet($this->set);

    expect(plannedNumbers())->toBe([100002, 100003])
        ->and($this->set->fresh()?->baseline_at?->toDateTimeString())->toBe('2026-11-27 04:00:00');
});

it('fans a listing out past a user whose pair throws and records it in the ring, so the set never sticks on it', function (): void {
    $this->allowPairFailures = true;
    $bad = Radar::factory()->filters(['price_max' => 700])->create();
    UserSetting::factory()->for($bad->user)->create(['quiet_start' => '08:30:00', 'quiet_end' => '09:00:00']);
    $good = Radar::factory()->filters(['price_max' => 700])->create();
    baselined($this->set, [100001]);
    $this->source->withPages([100003, 100002, 100001]);

    pollSet($this->set);

    expect($this->set->fresh()?->seen_numbers)->toBe([100003, 100002, 100001])
        ->and(RadarOutboxItem::query()->where('user_id', $good->user_id)->orderBy('listing_number')->pluck('listing_number')->all())->toBe([100002, 100003])
        ->and(RadarOutboxItem::query()->where('user_id', $bad->user_id)->count())->toBe(0);
});

it('fails the poll on a database failure of the fan-out with the listing outside the ring, so the next poll fans it out', function (string $state, ?string $words = null): void {
    $other = Radar::factory()->filters(['price_max' => 700])->create();
    baselined($this->set, [100001]);
    $this->source->withPages([100002, 100001]);
    $failure = SimulatedQueryFailure::onPairRead($state, words: $words);

    expect(fn () => pollSet($this->set))->toThrow(PDOException::class);

    expect(plannedNumbers())->toBe([])
        ->and($this->set->fresh()?->seen_numbers)->toBe([100001])
        ->and($this->set->fresh()?->last_polled_at?->toDateTimeString())->toBe('2026-11-27 04:55:00');

    $failure->times = 0;
    pollSet($this->set);

    expect(RadarOutboxItem::query()->where('listing_number', 100002)->orderBy('user_id')->pluck('user_id')->all())->toBe([$this->radar->user_id, $other->user_id])
        ->and($this->set->fresh()?->seen_numbers)->toBe([100002, 100001]);
})->with([
    'a lost connection' => '08006',
    'a deadlock twice' => '40P01',
    'a dropped connection pdo_pgsql reports as HY000' => ['HY000', 'General error: 7 server closed the connection unexpectedly'],
]);

it('backs off while the source is unavailable, without a failed job, and a success resets the count', function (): void {
    baselined($this->set, [100001]);
    $this->source->withPages([100002, 100001]);
    $this->source->failure = new SourceUnavailable;
    $next = [];

    foreach (range(1, 5) as $attempt) {
        PollFilterSet::dispatch($this->set->key);
        $set = $this->set->fresh();
        $next[] = [$set?->failures, (int) now()->diffInSeconds($set?->next_poll_at)];
    }

    expect($next)->toBe([[1, 600], [2, 1200], [3, 2400], [4, 3600], [5, 3600]])
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and($this->set->fresh()?->seen_numbers)->toBe([100001])
        ->and($this->set->fresh()?->last_polled_at?->toDateTimeString())->toBe('2026-11-27 04:55:00')
        ->and(RadarOutboxItem::query()->count())->toBe(0);

    $this->source->failure = null;
    pollSet($this->set);

    expect($this->set->fresh()?->failures)->toBe(0)
        ->and(plannedNumbers())->toBe([100002]);
});

it('polls again within a minute, without counting a failure, when the legacy limiter has no place for a burst of polls', function (): void {
    config(['legacy.rate.per_second' => 5, 'legacy.rate.background_share' => 0.4]);
    $limiter = app(LegacyLimiter::class);
    $this->source->before = function () use ($limiter): void {
        $limiter->acquire(true);
    };
    $this->source->withPages([100002, 100001]);
    $sets = array_map(function (int $i): RadarFilterSet {
        Radar::factory()->filters(['price_max' => 700 + $i])->create();

        return baselined(RadarFilterSet::factory()->filters(['price_max' => 700 + $i])->create(), [100001]);
    }, range(1, 10));

    foreach ($sets as $set) {
        pollSet($set);
    }

    $sets = array_map(fn (RadarFilterSet $set): RadarFilterSet => $set->fresh() ?? $set, $sets);
    $refused = array_values(array_filter($sets, fn (RadarFilterSet $set): bool => $set->last_polled_at?->toDateTimeString() === '2026-11-27 04:55:00'));

    expect(array_map(fn (RadarFilterSet $set): int => $set->failures, $sets))->toBe(array_fill(0, 10, 0))
        ->and($refused)->toHaveCount(8);

    foreach ($refused as $set) {
        expect((int) now()->diffInSeconds($set->next_poll_at))->toBeGreaterThanOrEqual(15)->toBeLessThanOrEqual(60)
            ->and($set->seen_numbers)->toBe([100001]);
    }
});

it('backs off while legacy answers that it is paused, as from an unavailable source', function (): void {
    baselined($this->set, [100001]);
    $this->source->withPages([100002, 100001]);
    $this->source->failure = new AccessDenied(AccessReason::Paused);

    pollSet($this->set);

    expect($this->set->fresh()?->failures)->toBe(1)
        ->and((int) now()->diffInSeconds($this->set->fresh()?->next_poll_at))->toBe(600)
        ->and(RadarOutboxItem::query()->count())->toBe(0);
});

it('backs off and plans nothing when a later page fails, leaving the ring as it was', function (): void {
    baselined($this->set, [100001]);
    $this->source->withPages([100004, 100003], [100002, 100001]);
    $this->source->before = function (string $method): void {
        if (count($this->source->callsOf('feed')) === 2) {
            throw new SourceUnavailable;
        }
    };

    pollSet($this->set);

    expect($this->set->fresh()?->failures)->toBe(1)
        ->and($this->set->fresh()?->seen_numbers)->toBe([100001])
        ->and(RadarOutboxItem::query()->count())->toBe(0);
});

it('keeps the ring of the listings fanned out before a poll died, so the next poll fans out only the rest', function (): void {
    baselined($this->set, [100001]);
    $this->source->withPages([100003, 100002, 100001]);
    $reads = 0;
    DB::listen(function (QueryExecuted $query) use (&$reads): void {
        if (str_contains($query->sql, 'from "listing_refs"') && ++$reads === 2) {
            throw new RuntimeException('the worker died before the second listing');
        }
    });

    expect(fn () => pollSet($this->set))->toThrow(RuntimeException::class);

    expect($this->set->fresh()?->seen_numbers)->toBe([100002, 100001])
        ->and(plannedNumbers())->toBe([100002]);
});

it('polls nothing while another poll of the same set runs, and releases its own lock when done', function (): void {
    baselined($this->set, [100001]);
    $this->source->withPages([100002, 100001]);
    $other = Cache::lock('radar:poll:'.$this->set->key, 90);
    expect($other->get())->toBeTrue();

    pollSet($this->set);

    expect($this->source->calls)->toBe([])
        ->and(RadarOutboxItem::query()->count())->toBe(0);

    $other->release();
    pollSet($this->set);

    expect(plannedNumbers())->toBe([100002])
        ->and(Cache::lock('radar:poll:'.$this->set->key, 90)->get())->toBeTrue();
});

it('polls nothing on the stub driver, whatever its fixtures hold', function (): void {
    $features = config('sources.features');
    $features['source.listings.feed']['default'] = ['*' => 'stub'];
    config(['sources.features' => $features]);

    pollSet($this->set);

    expect($this->set->fresh()?->baseline_at)->toBeNull()
        ->and($this->set->fresh()?->seen_numbers)->toBe([])
        ->and($this->source->calls)->toBe([])
        ->and(RadarOutboxItem::query()->count())->toBe(0);
});

it('polls nothing while the legacy driver answers from its fixtures (legacy.fake), so no fixture listing reaches a chat', function (): void {
    config(['legacy.fake' => true]);

    pollSet($this->set);

    expect($this->source->calls)->toBe([])
        ->and($this->set->fresh()?->baseline_at)->toBeNull()
        ->and(RadarOutboxItem::query()->count())->toBe(0);
});

it('polls nothing while matching is off, for a set without an active radar, or for a set that is gone', function (Closure $arrange): void {
    $arrange($this);

    pollSet($this->set);

    expect($this->source->calls)->toBe([])
        ->and($this->set->fresh()?->baseline_at)->toBeNull();
})->with([
    'matching off' => [fn ($test) => config(['radar.matching_enabled' => false])],
    'its radar paused' => [fn ($test) => $test->radar->forceFill(['active' => false])->save()],
    'the set gone' => [fn ($test) => RadarFilterSet::query()->whereKey($test->set->key)->delete()],
]);
