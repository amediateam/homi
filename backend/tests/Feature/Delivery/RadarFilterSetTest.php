<?php

use App\Models\RadarFilterSet;
use App\Services\Search\SearchFilters;
use Database\Factories\RadarFactory;
use Illuminate\Support\Facades\Date;

/*
 * WP-46, step 2: the row of one distinct filter set, which stage B's registry and poller fill. Its key is not
 * `filters_hash` alone: `SearchFilters::canonicalHash()` sorts the polygon's vertices, so two different areas drawn
 * through the same vertices share a hash (WP-45 security review). The key is SHA-256 of `filters_hash`, `:` and
 * `SearchFilters::polygonDigest()` (the vertices in their drawn order), and the hash has a column of its own.
 */

/** @param  array<string, mixed>  $overrides */
function filterSetFilters(array $overrides = []): SearchFilters
{
    return SearchFilters::fromNormalised([...RadarFactory::DEFAULT_FILTERS, ...$overrides]);
}

it('keys a filter set by the hash and the polygon as drawn', function (): void {
    $filters = filterSetFilters(['price_max' => 700]);

    expect(RadarFilterSet::keyFor($filters))->toBe(hash('sha256', $filters->canonicalHash().':none'))
        ->and(RadarFilterSet::keyFor($filters))->toMatch('/^[0-9a-f]{64}$/')
        ->and(RadarFilterSet::keyFor(filterSetFilters(['price_max' => 700])))->toBe(RadarFilterSet::keyFor($filters))
        ->and(RadarFilterSet::keyFor(filterSetFilters(['price_max' => 800])))->not->toBe(RadarFilterSet::keyFor($filters));
});

it('ignores posted_days, like the hash', function (): void {
    expect(RadarFilterSet::keyFor(filterSetFilters(['posted_days' => 3])))->toBe(RadarFilterSet::keyFor(filterSetFilters()));
});

it('tells apart two areas through the same vertices that share a filters hash', function (): void {
    $square = filterSetFilters(['polygon' => [[41.30, 69.20], [41.30, 69.30], [41.35, 69.30], [41.35, 69.20]]]);
    $bowTie = filterSetFilters(['polygon' => [[41.30, 69.20], [41.35, 69.30], [41.30, 69.30], [41.35, 69.20]]]);

    expect($square->canonicalHash())->toBe($bowTie->canonicalHash())
        ->and(RadarFilterSet::keyFor($square))->not->toBe(RadarFilterSet::keyFor($bowTie))
        ->and(RadarFilterSet::keyFor($square))->toBe(hash('sha256', $square->canonicalHash().':'.$square->polygonDigest()));
});

it('gives the columns of a set: the key, the hash, the 25 keys with posted_days null, the city and the deal', function (): void {
    $filters = filterSetFilters(['price_max' => 700, 'posted_days' => 7, 'deal' => 'sale']);

    $attributes = RadarFilterSet::filterAttributes($filters);

    expect($attributes)->toBe([
        'key' => RadarFilterSet::keyFor($filters),
        'filters_hash' => $filters->canonicalHash(),
        'filters' => [...$filters->toArray(), 'posted_days' => null],
        'city' => 'tashkent',
        'deal' => 'sale',
    ])
        ->and(array_keys($attributes['filters']))->toBe(SearchFilters::KEYS);
});

it('stores a set with an empty ring and no failures, and reads its filters back', function (): void {
    Date::setTestNow('2026-11-29 10:00:00');
    $filters = filterSetFilters(['price_max' => 700]);

    $set = RadarFilterSet::query()->create([...RadarFilterSet::filterAttributes($filters), 'next_poll_at' => now()]);
    $set = RadarFilterSet::query()->findOrFail(RadarFilterSet::keyFor($filters));

    expect($set->seen_numbers)->toBe([])
        ->and($set->failures)->toBe(0)
        ->and($set->baseline_at)->toBeNull()
        ->and($set->last_polled_at)->toBeNull()
        ->and($set->next_poll_at->toDateTimeString())->toBe('2026-11-29 10:00:00')
        ->and($set->searchFilters()->canonicalHash())->toBe($filters->canonicalHash());
});

it('makes sets with the factory', function (): void {
    $set = RadarFilterSet::factory()->create(['seen_numbers' => [100003, 100002]]);

    expect($set->fresh()?->seen_numbers)->toBe([100003, 100002])
        ->and($set->key)->toBe(RadarFilterSet::keyFor($set->searchFilters()));
});
