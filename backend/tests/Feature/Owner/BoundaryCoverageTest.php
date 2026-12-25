<?php

use App\Models\GeoBoundary;
use App\Services\Owner\BoundaryCoverage;

/*
 * Which codes of the reference have a boundary: read from the codes alone, so it answers without PostGIS. The commands
 * over it: `LaunchCheckTest` and `tests/Pgsql/Owner/PlaceLookupTest`.
 */

it('names every city and district of the reference on an empty table', function (): void {
    $coverage = app(BoundaryCoverage::class);
    $reference = ['tashkent' => ['chilonzor', 'yunusobod'], 'andijan' => []];

    expect($coverage->hasCountry())->toBeFalse()
        ->and($coverage->missingCities($reference))->toBe(['tashkent', 'andijan'])
        ->and($coverage->missingDistricts($reference))->toBe(['tashkent/chilonzor', 'tashkent/yunusobod']);
});

it('takes a boundary only for its own kind, and a district only in its own city', function (): void {
    GeoBoundary::factory()->create(['kind' => GeoBoundary::COUNTRY, 'code' => 'andijan']);
    GeoBoundary::factory()->create(['code' => 'tashkent']);
    GeoBoundary::factory()->create(['kind' => GeoBoundary::DISTRICT, 'code' => 'chilonzor', 'city_code' => 'tashkent']);
    GeoBoundary::factory()->create(['kind' => GeoBoundary::DISTRICT, 'code' => 'yunusobod', 'city_code' => 'andijan']);

    $coverage = app(BoundaryCoverage::class);
    $reference = ['tashkent' => ['chilonzor', 'yunusobod'], 'andijan' => []];

    expect($coverage->hasCountry())->toBeTrue()
        ->and($coverage->missingCities($reference))->toBe(['andijan'])
        ->and($coverage->missingDistricts($reference))->toBe(['tashkent/yunusobod']);
});

it('reads the districts of each city from the reference', function (): void {
    $reference = app(BoundaryCoverage::class)->reference();

    expect(array_keys($reference))->toBe(['tashkent', 'tashkent_region', 'andijan'])
        ->and($reference['tashkent'])->toContain('chilonzor')
        ->and($reference['andijan'])->toBe([]);
});
