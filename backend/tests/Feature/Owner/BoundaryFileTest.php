<?php

use Illuminate\Support\Facades\Http;
use Laravel\Pennant\Feature;

/*
 * WP-84, WP-98, DEC-79: the dataset of the place picker, `resources/geo/boundaries-uz.geojson`, read as a file: the
 * loader refuses it whole for one code the reference does not know, and says nothing about a code it lacks — an owner in
 * a city without a boundary cannot publish. The codes are those of HOMI's own reference data, the `native` driver.
 * PostGIS judges the shapes and the points in `tests/Pgsql/Owner/BoundaryDatasetTest`. The file is read a feature at a
 * time: decoded whole and kept by every test, it took the suite over the memory limit.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    /** Every feature of the file, which `build_boundaries.py` writes one a line. */
    $this->features = function (): Generator {
        foreach (new SplFileObject(resource_path('geo/boundaries-uz.geojson')) as $line) {
            if (str_starts_with((string) $line, '{"type":"Feature",')) {
                yield json_decode(rtrim((string) $line, ",\n"), true, flags: JSON_THROW_ON_ERROR);
            }
        }
    };
    /** The codes of a kind; a district as `city/district`. */
    $this->codes = function (string $kind): array {
        $codes = [];

        foreach (($this->features)() as ['properties' => $properties]) {
            if ($properties['kind'] === $kind) {
                $codes[] = implode('/', array_filter([$properties['city_code'] ?? null, $properties['code']]));
            }
        }

        return $codes;
    };
});

it('holds a boundary for every city and district of the reference and for no other', function (): void {
    $this->artisan('reference:load')->assertSuccessful();
    Feature::globally()->activate('source.reference', ['everyone' => 'native']);
    Feature::flushCache();
    $cities = $this->getJson('/api/v1/reference')->assertOk()->json('data.cities');
    $districts = array_merge(...array_map(fn (array $city): array => array_map(fn (array $district): string => $city['code'].'/'.$district['code'], $city['districts']), $cities));

    expect($districts)->not->toBeEmpty()
        ->and(($this->codes)('country'))->toBe(['uz'])
        ->and(($this->codes)('city'))->toEqualCanonicalizing(array_column($cities, 'code'))
        ->and(($this->codes)('district'))->toEqualCanonicalizing($districts);
});

it('holds a boundary for every other city the bot names, or its README names the city as missing', function (): void {
    $named = array_keys(trans('bot.city_names', [], 'ru'));
    $readme = (string) file_get_contents(resource_path('geo/README.md'));
    $missing = array_values(array_diff($named, ($this->codes)('city')));

    expect($named)->toContain('tashkent')
        ->and(array_values(array_filter($missing, fn (string $code): bool => ! str_contains(strtolower($readme), $code))))
        ->toBe([], 'Name these cities in resources/geo/README.md: they have no boundary.');
});

it('holds closed rings of longitude and latitude around Uzbekistan', function (): void {
    $broken = [];

    foreach (($this->features)() as $feature) {
        $code = $feature['properties']['code'];
        expect($feature['geometry']['type'])->toBe('MultiPolygon', $code);

        foreach (array_merge(...$feature['geometry']['coordinates']) as $ring) {
            $outside = array_filter($ring, fn (array $point): bool => count($point) !== 2 || $point[0] < 55 || $point[0] > 74 || $point[1] < 37 || $point[1] > 46);

            if (count($ring) < 4 || $ring[0] !== $ring[count($ring) - 1] || $outside !== []) {
                $broken[] = $code;
            }
        }
    }

    expect($broken)->toBe([]);
});

it('carries the licence and the credit OpenStreetMap asks for', function (): void {
    $file = (string) file_get_contents(resource_path('geo/boundaries-uz.geojson'));
    $head = strstr($file, '"features"', true);

    expect(json_validate($file))->toBeTrue()
        ->and($head)->toContain('(ODbL)', '"attribution": "© OpenStreetMap contributors"');
});
