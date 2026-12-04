<?php

namespace App\Services\Owner;

use App\Models\GeoBoundary;
use App\Services\Owner\Contracts\PlaceLookup;
use App\Services\Owner\Data\OwnerPlace;
use App\Services\Sources\Data\GeoPoint;
use Illuminate\Support\Facades\DB;

/**
 * `PlaceLookup` on PostGIS (WP-84): `ST_Covers` over `geo_boundaries`, so a point on a border belongs to the polygon.
 * Where two cities cover a point (a city inside its region), the smaller one answers. The point is bound as two
 * numbers, never written into the SQL.
 */
final class PostgisPlaceLookup implements PlaceLookup
{
    private const string POINT = 'ST_SetSRID(ST_MakePoint(?, ?), 4326)';

    public function at(GeoPoint $point): OwnerPlace
    {
        $row = DB::selectOne(
            'select c.code as city, (select d.code from geo_boundaries d where d.kind = ? and d.city_code = c.code and ST_Covers(d.geom, '.self::POINT.') order by ST_Area(d.geom) limit 1) as district'
            .' from geo_boundaries c where c.kind = ? and ST_Covers(c.geom, '.self::POINT.') order by ST_Area(c.geom) limit 1',
            [GeoBoundary::DISTRICT, $point->lon, $point->lat, GeoBoundary::CITY, $point->lon, $point->lat],
        );

        $city = is_object($row) && is_string($row->city ?? null) ? $row->city : null;
        $district = is_object($row) && is_string($row->district ?? null) ? $row->district : null;

        return new OwnerPlace($city, $district);
    }

    public function inside(GeoPoint $point, ?string $city): bool
    {
        $country = 'exists (select 1 from geo_boundaries where kind = ? and ST_Covers(geom, '.self::POINT.'))';
        $row = $city === null
            ? DB::selectOne("select {$country} as country, true as city", [GeoBoundary::COUNTRY, $point->lon, $point->lat])
            : DB::selectOne(
                "select {$country} as country, exists (select 1 from geo_boundaries where kind = ? and code = ? and ST_Covers(geom, ".self::POINT.')) as city',
                [GeoBoundary::COUNTRY, $point->lon, $point->lat, GeoBoundary::CITY, $city, $point->lon, $point->lat],
            );

        return is_object($row) && (bool) ($row->country ?? false) && (bool) ($row->city ?? false);
    }

    public function loaded(): bool
    {
        return GeoBoundary::query()->where('kind', GeoBoundary::COUNTRY)->exists()
            && GeoBoundary::query()->where('kind', GeoBoundary::CITY)->exists();
    }
}
