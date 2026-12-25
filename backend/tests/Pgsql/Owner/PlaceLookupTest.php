<?php

use App\Models\GeoBoundary;
use App\Services\Owner\Data\OwnerPlace;
use App\Services\Owner\PostgisPlaceLookup;
use App\Services\Sources\Data\GeoPoint;

/*
 * WP-84, "Location": `PostgisPlaceLookup` over the synthetic boundaries of `resources/fixtures/geo/boundaries.test.geojson`
 * loaded by `geo:load-boundaries`, and the command's refusal of a code the reference does not know.
 */

function loadTestBoundaries(?string $path = null): int
{
    return test()->artisan('geo:load-boundaries', [
        'path' => $path ?? resource_path('fixtures/geo/boundaries.test.geojson'),
        '--source' => 'synthetic test polygons',
        '--licence' => 'none',
        '--attribution' => 'HOMI tests',
    ])->run();
}

/**
 * The synthetic boundaries without some codes, as a new file.
 *
 * @param  list<string>  $codes
 */
function boundariesWithout(array $codes): string
{
    $collection = json_decode((string) file_get_contents(resource_path('fixtures/geo/boundaries.test.geojson')), true);
    $collection['features'] = array_values(array_filter($collection['features'], fn (array $feature): bool => ! in_array($feature['properties']['code'], $codes, true)));
    $file = (string) tempnam(sys_get_temp_dir(), 'homi-geo-');
    file_put_contents($file, json_encode($collection));

    return $file;
}

beforeEach(function (): void {
    expect(loadTestBoundaries())->toBe(0);
});

it('answers the city and the district of a point inside a district', function (): void {
    expect((new PostgisPlaceLookup)->at(new GeoPoint(41.28512, 69.20345)))->toEqual(new OwnerPlace('tashkent', 'chilonzor'));
});

it('answers the city and no district for a point of the city outside every district', function (): void {
    expect((new PostgisPlaceLookup)->at(new GeoPoint(41.38, 69.15)))->toEqual(new OwnerPlace('tashkent', null));
});

it('answers neither for a point abroad', function (): void {
    expect((new PostgisPlaceLookup)->at(new GeoPoint(55.75, 37.62)))->toEqual(new OwnerPlace(null, null));
});

it('checks a point against the country and the city of the form', function (): void {
    $lookup = new PostgisPlaceLookup;

    expect($lookup->loaded())->toBeTrue()
        ->and($lookup->inside(new GeoPoint(41.28512, 69.20345), 'tashkent'))->toBeTrue()
        ->and($lookup->inside(new GeoPoint(41.28512, 69.20345), 'andijan'))->toBeFalse()
        ->and($lookup->inside(new GeoPoint(40.78, 72.35), 'andijan'))->toBeTrue()
        ->and($lookup->inside(new GeoPoint(55.75, 37.62), 'tashkent'))->toBeFalse()
        ->and($lookup->inside(new GeoPoint(41.28512, 69.20345), null))->toBeTrue()
        ->and($lookup->inside(new GeoPoint(55.75, 37.62), null))->toBeFalse();
});

it('stores the dataset\'s source, licence and attribution with every row, and replaces the rows on a reload', function (): void {
    expect(loadTestBoundaries())->toBe(0)
        ->and(GeoBoundary::query()->count())->toBe(5)
        ->and(GeoBoundary::query()->distinct()->pluck('attribution')->all())->toBe(['HOMI tests'])
        ->and(GeoBoundary::query()->where('kind', 'district')->pluck('city_code')->unique()->values()->all())->toBe(['tashkent']);
});

it('lists the reference cities and districts that have no boundary after a load, and exits 0', function (): void {
    $options = ['path' => boundariesWithout(['andijan', 'chilonzor']), '--source' => 's', '--licence' => 'l', '--attribution' => 'a'];

    try {
        test()->artisan('geo:load-boundaries', $options)
            ->expectsOutputToContain('3 boundaries loaded.')
            ->expectsOutputToContain('Reference cities without a boundary, whose owners cannot place a point: tashkent_region, andijan')
            ->expectsOutputToContain('tashkent/chilonzor')
            ->assertSuccessful();
    } finally {
        @unlink($options['path']);
    }
});

it('loads nothing when a code is not in the reference, and keeps the rows it had', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'homi-geo-');
    $collection = json_decode((string) file_get_contents(resource_path('fixtures/geo/boundaries.test.geojson')), true);
    $collection['features'][2]['properties']['code'] = 'atlantis';
    file_put_contents($file, json_encode($collection));

    try {
        test()->artisan('geo:load-boundaries', ['path' => $file, '--source' => 's', '--licence' => 'l', '--attribution' => 'a'])
            ->expectsOutputToContain('tashkent/atlantis')
            ->assertFailed();
    } finally {
        @unlink($file);
    }

    expect(GeoBoundary::query()->count())->toBe(5)
        ->and(GeoBoundary::query()->where('code', 'atlantis')->exists())->toBeFalse()
        ->and(GeoBoundary::query()->distinct()->pluck('source')->all())->toBe(['synthetic test polygons']);
});

it('refuses a load without the dataset\'s licence', function (): void {
    test()->artisan('geo:load-boundaries', ['path' => resource_path('fixtures/geo/boundaries.test.geojson'), '--source' => 's', '--attribution' => 'a'])
        ->expectsOutputToContain('--licence is required')
        ->assertFailed();
});
