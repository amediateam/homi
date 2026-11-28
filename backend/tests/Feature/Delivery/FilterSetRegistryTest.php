<?php

use App\Models\Radar;
use App\Models\RadarFilterSet;
use App\Services\Delivery\FilterSetRegistry;
use Illuminate\Support\Facades\Date;

/*
 * WP-46, step 6: `FilterSetRegistry` keeps one row of `radar_filter_sets` per distinct search of the active radars, so
 * the poller asks the source once per search, whoever holds it (RK-25). A save inserts the set of the radar's present
 * search when it is missing and leaves an existing one as it is — its ring, baseline and failures belong to every user
 * of the set — except a set that no other active radar holds and that was not polled since this radar's write: its
 * ring is stale, so it is baselined again. `RadarSaved` carries no old hash, so the set of a replaced search is left
 * behind; the poller takes only sets with an active radar, and `prune()` removes the others an hour after their last
 * write.
 */

beforeEach(function (): void {
    Date::setTestNow('2026-11-29 10:00:00');
    $this->registry = app(FilterSetRegistry::class);
});

/** @return list<array{0: float, 1: float}> a square, its vertices in drawn order */
function registrySquare(): array
{
    return [[41.30, 69.20], [41.30, 69.30], [41.35, 69.30], [41.35, 69.20]];
}

/** @return list<array{0: float, 1: float}> the square's vertices drawn as a bow tie: another area, the same hash */
function registryBowTie(): array
{
    return [[41.30, 69.20], [41.35, 69.30], [41.30, 69.30], [41.35, 69.20]];
}

it('inserts the set of an active radar\'s search: the key, the filters without posted_days, an empty ring, due now', function (): void {
    $radar = Radar::factory()->filters(['price_max' => 700, 'posted_days' => 7])->create();

    $set = $this->registry->sync($radar);

    expect($set?->key)->toBe(RadarFilterSet::keyFor($radar->searchFilters()))
        ->and($set?->filters_hash)->toBe($radar->filters_hash)
        ->and($set?->filters)->toBe([...$radar->filters, 'posted_days' => null])
        ->and([$set?->city, $set?->deal])->toBe(['tashkent', 'rent_long'])
        ->and($set?->seen_numbers)->toBe([])
        ->and([$set?->baseline_at, $set?->last_polled_at, $set?->failures])->toBe([null, null, 0])
        ->and($set?->next_poll_at->toDateTimeString())->toBe('2026-11-29 10:00:00')
        ->and(RadarFilterSet::query()->count())->toBe(1);
});

it('keeps one set for the equal searches of two users and leaves it as it is when the second one is saved', function (): void {
    $first = Radar::factory()->filters(['price_max' => 700])->create();
    $this->registry->sync($first);
    RadarFilterSet::query()->update(['seen_numbers' => '[100002,100001]', 'baseline_at' => '2026-11-29 09:00:00', 'last_polled_at' => '2026-11-29 09:55:00', 'next_poll_at' => '2026-11-29 10:05:00', 'failures' => 2]);
    $before = RadarFilterSet::query()->sole()->toArray();
    Date::setTestNow('2026-11-29 10:01:00');
    $second = Radar::factory()->filters(['price_max' => 700, 'posted_days' => 3])->create(['created_at' => now(), 'updated_at' => now()]);

    $set = $this->registry->sync($second);

    expect($first->user_id)->not->toBe($second->user_id)
        ->and(RadarFilterSet::query()->count())->toBe(1)
        ->and($set?->toArray())->toBe($before);
});

it('makes no set for a paused radar', function (): void {
    expect($this->registry->sync(Radar::factory()->paused()->create()))->toBeNull()
        ->and(RadarFilterSet::query()->count())->toBe(0);
});

it('makes two sets for two areas drawn through the same vertices', function (): void {
    $square = Radar::factory()->filters(['polygon' => registrySquare()])->create();
    $bowTie = Radar::factory()->filters(['polygon' => registryBowTie()])->create();

    $this->registry->sync($square);
    $this->registry->sync($bowTie);

    expect($square->filters_hash)->toBe($bowTie->filters_hash)
        ->and(RadarFilterSet::query()->pluck('key')->sort()->values()->all())->toBe(collect([
            RadarFilterSet::keyFor($square->searchFilters()), RadarFilterSet::keyFor($bowTie->searchFilters()),
        ])->sort()->values()->all());
});

it('baselines a set again that no other active radar holds and that was not polled since the radar was written', function (): void {
    $old = Radar::factory()->filters(['price_max' => 700])->create();
    $this->registry->sync($old);
    RadarFilterSet::query()->update(['seen_numbers' => '[100002,100001]', 'baseline_at' => '2026-11-28 09:00:00', 'last_polled_at' => '2026-11-28 20:00:00', 'next_poll_at' => '2026-11-28 20:05:00', 'failures' => 3]);
    $old->forceFill(['active' => false, 'paused_at' => '2026-11-28 20:01:00'])->save();
    $new = Radar::factory()->filters(['price_max' => 700])->create(['created_at' => now(), 'updated_at' => now()]);

    $set = $this->registry->sync($new);

    expect($set?->seen_numbers)->toBe([])
        ->and([$set?->baseline_at, $set?->failures])->toBe([null, 0])
        ->and($set?->next_poll_at->toDateTimeString())->toBe('2026-11-29 10:00:00');
});

it('keeps the ring of a live set when its only radar is saved again with another posted_days, the same search', function (): void {
    $radar = Radar::factory()->filters(['price_max' => 700, 'posted_days' => 3])->create();
    $this->registry->sync($radar);
    RadarFilterSet::query()->update(['seen_numbers' => '[100002,100001]', 'baseline_at' => '2026-11-29 08:00:00', 'last_polled_at' => '2026-11-29 09:56:00', 'next_poll_at' => '2026-11-29 10:01:10']);
    $before = RadarFilterSet::query()->sole()->toArray();
    $radar->forceFill(['filters' => [...$radar->filters, 'posted_days' => 7], 'updated_at' => now()])->save();

    $set = $this->registry->sync($radar);

    expect($set?->key)->toBe($before['key'])
        ->and($set?->toArray())->toBe($before);
});

it('keeps the ring of a set backing off after a source failure when its only radar is saved again', function (): void {
    $radar = Radar::factory()->filters(['price_max' => 700])->create(['updated_at' => now()]);
    $this->registry->sync($radar);
    RadarFilterSet::query()->update(['seen_numbers' => '[100001]', 'baseline_at' => '2026-11-29 08:00:00', 'last_polled_at' => '2026-11-29 09:20:00', 'next_poll_at' => '2026-11-29 10:30:00', 'failures' => 3]);
    $before = RadarFilterSet::query()->sole()->toArray();

    expect($this->registry->sync($radar)?->toArray())->toBe($before);
});

it('does not baseline the set again when the save is replayed after a poll', function (): void {
    $radar = Radar::factory()->filters(['price_max' => 700])->create(['created_at' => now(), 'updated_at' => now()]);
    $this->registry->sync($radar);
    Date::setTestNow('2026-11-29 10:06:00');
    RadarFilterSet::query()->update(['seen_numbers' => '[100001]', 'baseline_at' => '2026-11-29 10:05:00', 'last_polled_at' => '2026-11-29 10:05:00', 'next_poll_at' => '2026-11-29 10:10:00']);
    $before = RadarFilterSet::query()->sole()->toArray();

    $this->registry->sync($radar);

    expect(RadarFilterSet::query()->sole()->toArray())->toBe($before);
});

it('tells whether a set has an active radar of its own search', function (): void {
    $square = Radar::factory()->filters(['polygon' => registrySquare()])->create();
    $bowTie = Radar::factory()->filters(['polygon' => registryBowTie()])->paused()->create();
    $squareSet = RadarFilterSet::factory()->filters(['polygon' => registrySquare()])->create();
    $bowTieSet = RadarFilterSet::factory()->filters(['polygon' => registryBowTie()])->create();

    expect($this->registry->hasActiveRadar($squareSet))->toBeTrue()
        ->and($this->registry->hasActiveRadar($bowTieSet))->toBeFalse();

    $square->forceFill(['active' => false])->save();
    expect($this->registry->hasActiveRadar($squareSet))->toBeFalse()
        ->and($bowTie->filters_hash)->toBe($square->filters_hash);
});

it('prunes the sets without an active radar an hour after their last write, a polygon twin too', function (): void {
    $kept = Radar::factory()->filters(['price_max' => 700])->create();
    $this->registry->sync($kept);
    Radar::factory()->filters(['polygon' => registrySquare()])->create();
    RadarFilterSet::factory()->filters(['polygon' => registrySquare()])->create();
    $twin = RadarFilterSet::factory()->filters(['polygon' => registryBowTie()])->create();
    $orphan = RadarFilterSet::factory()->filters(['price_max' => 800])->create();
    Radar::factory()->filters(['price_max' => 900])->paused()->create();
    $paused = RadarFilterSet::factory()->filters(['price_max' => 900])->create();
    Date::setTestNow('2026-11-29 10:59:00');
    $recent = RadarFilterSet::factory()->filters(['price_max' => 1000])->create();
    Date::setTestNow('2026-11-29 11:30:00');

    $pruned = $this->registry->prune(now());

    expect($pruned)->toBe(3)
        ->and(RadarFilterSet::query()->find($twin->key))->toBeNull()
        ->and(RadarFilterSet::query()->find($orphan->key))->toBeNull()
        ->and(RadarFilterSet::query()->find($paused->key))->toBeNull()
        ->and(RadarFilterSet::query()->find($recent->key))->not->toBeNull()
        ->and(RadarFilterSet::query()->count())->toBe(3);
});
