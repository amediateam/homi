<?php

use App\Models\GeoBoundary;
use App\Services\Owner\BoundaryCoverage;
use App\Services\Owner\Data\OwnerPlace;
use App\Services\Owner\PostgisPlaceLookup;
use App\Services\Sources\Data\GeoPoint;
use Illuminate\Support\Facades\DB;
use Laravel\Pennant\Feature;

/*
 * WP-84, WP-98, DEC-79: the real dataset, `resources/geo/boundaries-uz.geojson`, loaded with the options of its README, then
 * asked on PostGIS. Its codes are those of the `native` reference. `PlaceLookupTest` covers the lookup and the command on the synthetic boundaries.
 */

beforeEach(function (): void {
    $this->artisan('reference:load')->assertSuccessful();
    Feature::globally()->activate('source.reference', ['everyone' => 'native']);
    Feature::flushCache();

    $this->artisan('geo:load-boundaries', [
        'path' => resource_path('geo/boundaries-uz.geojson'),
        '--source' => 'OpenStreetMap, 2026-12-25T21:09:21Z',
        '--licence' => 'ODbL 1.0, https://opendatacommons.org/licenses/odbl/1-0/',
        '--attribution' => '© OpenStreetMap contributors, https://www.openstreetmap.org/copyright',
    ])->assertSuccessful();
});

it('loads every feature of the file as a shape PostGIS calls valid', function (): void {
    $collection = json_decode((string) file_get_contents(resource_path('geo/boundaries-uz.geojson')), true, flags: JSON_THROW_ON_ERROR);
    $invalid = DB::select('select kind, city_code, code, ST_IsValidReason(geom) as reason from geo_boundaries where not ST_IsValid(geom) or ST_IsEmpty(geom)');

    expect(GeoBoundary::query()->count())->toBe(count($collection['features']))
        ->and($invalid)->toBe([]);
});

it('has the country and every city and district of the reference', function (): void {
    $coverage = app(BoundaryCoverage::class);

    expect($coverage->hasCountry())->toBeTrue()
        ->and($coverage->missingCities($coverage->reference()))->toBe([])
        ->and($coverage->missingDistricts($coverage->reference()))->toBe([]);
});

it('answers the city and the district of a real point, and none outside', function (float $lat, float $lon, ?string $city, ?string $district): void {
    expect((new PostgisPlaceLookup)->at(new GeoPoint($lat, $lon)))->toEqual(new OwnerPlace($city, $district));
})->with([
    'a point in Chilonzor' => [41.2782, 69.2059, 'tashkent', 'chilonzor'],
    'a point in Yunusobod, outside Chilonzor' => [41.3300, 69.2844, 'tashkent', 'yunusobod'],
    'a point in Qibray, outside Tashkent' => [41.3859, 69.4595, 'tashkent_region', 'qibray'],
    'Yangi Toshkent' => [41.2400, 69.4200, 'tashkent', 'yangi_toshkent'],
    'Andijan, a city of its own inside its region' => [40.7800, 72.3500, 'andijan', null],
    'Asaka in the Andijan region' => [40.6415, 72.2387, 'andijan_region', 'asaka'],
    'Bekabad, a town with a district of its name around it' => [40.2208, 69.2697, 'tashkent_region', 'bekobod'],
    'Samarkand' => [39.6547, 66.9758, 'samarkand_region', 'samarqand'],
    'Nukus' => [42.4602, 59.6166, 'karakalpakstan', 'nukus'],
    'Sokh, an enclave in Kyrgyzstan' => [39.9600, 71.1300, 'fergana_region', 'sox'],
    // The five towns whose outline is no boundary of a district (docs/infrastructure/geo-boundaries.md).
    'Jizzakh' => [40.1160, 67.8420, 'jizzakh_region', 'jizzax'],
    'Termez' => [37.2240, 67.2780, 'surkhandarya_region', 'termiz'],
    'Urgench' => [41.5500, 60.6320, 'khorezm_region', 'urganch'],
    'Khiva' => [41.3780, 60.3640, 'khorezm_region', 'xiva'],
    'Shirin' => [40.2303, 69.1263, 'syrdarya_region', 'shirin'],
    'Saryagash in Kazakhstan' => [41.4600, 69.1700, null, null],
]);

it('takes a point for Tashkent only inside Tashkent', function (float $lat, float $lon, bool $inTashkent, bool $inCountry): void {
    $lookup = new PostgisPlaceLookup;

    expect($lookup->inside(new GeoPoint($lat, $lon), 'tashkent'))->toBe($inTashkent)
        ->and($lookup->inside(new GeoPoint($lat, $lon), null))->toBe($inCountry);
})->with([
    'Chilonzor' => [41.2782, 69.2059, true, true],
    'Qibray, next to the city' => [41.3859, 69.4595, false, true],
    'Saryagash in Kazakhstan' => [41.4600, 69.1700, false, false],
]);

it('keeps every district inside its city, but for the metres a simplified border may move', function (): void {
    $outside = DB::select(
        'select d.city_code, d.code from geo_boundaries d join geo_boundaries c on c.kind = ? and c.code = d.city_code'
        .' where d.kind = ? and ST_Area(ST_Difference(d.geom, c.geom)::geography) > 0.01 * ST_Area(d.geom::geography)',
        [GeoBoundary::CITY, GeoBoundary::DISTRICT],
    );

    expect($outside)->toBe([]);
});
