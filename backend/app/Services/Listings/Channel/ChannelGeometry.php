<?php

namespace App\Services\Listings\Channel;

use App\Casts\GeoPointCast;
use App\Models\ChannelListing;
use App\Services\Listings\Native\NativeGeometry;
use App\Services\Sources\Data\GeoPoint;
use App\Services\Sources\Data\ReferenceData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Pdo\Sqlite;

/** SQLite calls the owner feed's geometry in the query, so limits and counts still apply after the polygon. */
final class ChannelGeometry
{
    /**
     * @param  Builder<ChannelListing>  $query
     * @param  list<GeoPoint>  $polygon
     */
    public static function within(Builder $query, array $polygon): void
    {
        $pdo = DB::connection()->getPdo();
        if ($pdo instanceof Sqlite) {
            $pdo->createFunction('channel_covers', static fn (?string $point): int => (int) ($point !== null && NativeGeometry::contains(GeoPointCast::parse($point), $polygon)), 1);
            $query->whereRaw('channel_covers(location) = 1');

            return;
        }

        $polygon = self::clip($polygon);
        if ($polygon === []) {
            $query->whereRaw('1 = 0');

            return;
        }
        $points = implode(',', array_map(fn (GeoPoint $p): string => $p->lon.' '.$p->lat, [...$polygon, $polygon[0]]));
        $query->whereRaw('ST_Covers(CAST(? AS geography), location)', ["SRID=4326;POLYGON(({$points}))"]);
    }

    /**
     * The part of a polygon inside a box around Uzbekistan (Sutherland-Hodgman): nothing lies outside it, and PostGIS
     * fails on an edge half around the globe.
     *
     * @param  list<GeoPoint>  $polygon
     * @return list<GeoPoint> Empty when the polygon lies outside.
     */
    public static function clip(array $polygon): array
    {
        foreach ([['lon', 54.0, 1], ['lon', 75.0, -1], ['lat', 35.0, 1], ['lat', 47.0, -1]] as [$axis, $limit, $side]) {
            $kept = [];
            foreach ($polygon as $index => $to) {
                $from = $polygon[($index ?: count($polygon)) - 1];
                $fromIn = ($from->{$axis} - $limit) * $side >= 0;
                if ($fromIn !== (($to->{$axis} - $limit) * $side >= 0)) {
                    $share = ($limit - $from->{$axis}) / ($to->{$axis} - $from->{$axis});
                    $kept[] = $axis === 'lon'
                        ? new GeoPoint($from->lat + ($to->lat - $from->lat) * $share, $limit)
                        : new GeoPoint($limit, $from->lon + ($to->lon - $from->lon) * $share);
                }
                if (($to->{$axis} - $limit) * $side >= 0) {
                    $kept[] = $to;
                }
            }
            $polygon = $kept;
            if (count($polygon) < 3) {
                return [];
            }
        }

        return $polygon;
    }

    /**
     * Select the actual sort key, including the rounding and the centre of each covered city.
     *
     * @param  Builder<ChannelListing>  $query
     */
    public static function distance(Builder $query, ReferenceData $reference): void
    {
        if ($reference->cities === []) {
            $query->selectRaw('NULL AS center_km');

            return;
        }

        $bindings = [];
        foreach ($reference->cities as $city) {
            $bindings[] = $city->code;
            $bindings[] = GeoPointCast::ewkt($city->center);
        }
        $center = 'CASE city '.str_repeat('WHEN ? THEN ? ', count($reference->cities)).'END';
        $pdo = DB::connection()->getPdo();
        if ($pdo instanceof Sqlite) {
            $pdo->createFunction('channel_km', static fn (?string $point, ?string $center): ?float => $point === null || $center === null
                ? null : round(NativeGeometry::km(GeoPointCast::parse($point), GeoPointCast::parse($center)), 1), 2);
            $query->selectRaw("CAST(channel_km(location, {$center}) AS REAL) AS center_km", $bindings);

            return;
        }

        $query->selectRaw("ROUND(CAST(ST_Distance(location, CAST({$center} AS geography), false) / 1000 AS numeric), 1) AS center_km", $bindings);
    }
}
