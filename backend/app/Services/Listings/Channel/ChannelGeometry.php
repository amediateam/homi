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

        // Nothing lies outside Uzbekistan, and PostGIS fails on an edge half around the globe.
        $ring = [...$polygon, $polygon[0]];
        $points = implode(',', array_map(fn (GeoPoint $p): string => min(max($p->lon, 54), 75).' '.min(max($p->lat, 35), 47), $ring));
        $query->whereRaw('ST_Covers(CAST(? AS geography), location)', ["SRID=4326;POLYGON(({$points}))"]);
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
