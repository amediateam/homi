<?php

namespace Tests\Support;

use App\Services\Owner\Contracts\PlaceLookup;
use App\Services\Owner\Data\OwnerPlace;
use App\Services\Sources\Data\GeoPoint;

/**
 * `PlaceLookup` over the synthetic boundaries of `resources/fixtures/geo/boundaries.test.geojson`, in PHP (ray
 * casting), for the Feature suites on SQLite and PostgreSQL alike (`tests/Pest.php`). `empty()` answers as a database
 * without boundaries. `tests/Pgsql/Owner/PlaceLookupTest.php` checks `PostgisPlaceLookup` on the same file.
 */
final class FakePlaceLookup implements PlaceLookup
{
    /** @param  list<array{kind: string, code: string, city_code: string|null, rings: list<list<array{0: float, 1: float}>>}>  $boundaries */
    private function __construct(private readonly array $boundaries) {}

    public static function fromFixture(): self
    {
        /** @var array{features: list<array{properties: array{kind: string, code: string, city_code?: string}, geometry: array{type: string, coordinates: array<int, mixed>}}>} $collection */
        $collection = json_decode((string) file_get_contents(resource_path('fixtures/geo/boundaries.test.geojson')), true, flags: JSON_THROW_ON_ERROR);
        $boundaries = [];

        foreach ($collection['features'] as $feature) {
            $polygons = $feature['geometry']['type'] === 'Polygon' ? [$feature['geometry']['coordinates']] : $feature['geometry']['coordinates'];
            $rings = [];

            foreach ($polygons as $polygon) {
                /** @var list<list<array{0: float, 1: float}>> $polygon */
                $rings[] = $polygon[0];
            }

            $boundaries[] = ['kind' => $feature['properties']['kind'], 'code' => $feature['properties']['code'], 'city_code' => $feature['properties']['city_code'] ?? null, 'rings' => $rings];
        }

        return new self($boundaries);
    }

    public static function empty(): self
    {
        return new self([]);
    }

    public function at(GeoPoint $point): OwnerPlace
    {
        $city = $this->first('city', null, $point);

        return new OwnerPlace($city, $city === null ? null : $this->first('district', $city, $point));
    }

    public function inside(GeoPoint $point, ?string $city): bool
    {
        return $this->first('country', null, $point) !== null && ($city === null || $this->covers('city', $city, $point));
    }

    public function loaded(): bool
    {
        return $this->boundaries !== [];
    }

    private function first(string $kind, ?string $cityCode, GeoPoint $point): ?string
    {
        foreach ($this->boundaries as $boundary) {
            if ($boundary['kind'] === $kind && ($cityCode === null || $boundary['city_code'] === $cityCode) && self::within($boundary['rings'], $point)) {
                return $boundary['code'];
            }
        }

        return null;
    }

    private function covers(string $kind, string $code, GeoPoint $point): bool
    {
        foreach ($this->boundaries as $boundary) {
            if ($boundary['kind'] === $kind && $boundary['code'] === $code && self::within($boundary['rings'], $point)) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<list<array{0: float, 1: float}>>  $rings */
    private static function within(array $rings, GeoPoint $point): bool
    {
        foreach ($rings as $ring) {
            $inside = false;
            $count = count($ring);

            for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
                [$xi, $yi] = $ring[$i];
                [$xj, $yj] = $ring[$j];

                if (($yi > $point->lat) !== ($yj > $point->lat) && $point->lon < ($xj - $xi) * ($point->lat - $yi) / ($yj - $yi) + $xi) {
                    $inside = ! $inside;
                }
            }

            if ($inside) {
                return true;
            }
        }

        return false;
    }
}
