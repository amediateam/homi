<?php

namespace App\Services\Listings\Native;

use App\Services\Owner\ShownPoint;
use App\Services\Sources\Data\GeoPoint;

/**
 * The geometry of the mixed feed (WP-86), pure: whether a point lies inside a search polygon, and the great-circle
 * distance. `NativeListingFilter` and WP-84's `DemandMatcher` share `contains()`, so the feed and the demand count read a
 * polygon alike; `NativeListingPresenter` takes `km()` for `center_km`. Both are only ever given the shown point of an
 * owner listing, never its true point (SEC-REQ-052).
 */
final class NativeGeometry
{
    /**
     * Ray casting with longitude as x and latitude as y; the polygon is open (its last vertex joins the first). A point on
     * a vertex or an edge may fall either way.
     *
     * @param  list<GeoPoint>  $polygon
     */
    public static function contains(GeoPoint $point, array $polygon): bool
    {
        $inside = false;
        $count = count($polygon);

        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            $a = $polygon[$i];
            $b = $polygon[$j];

            if (($a->lat > $point->lat) !== ($b->lat > $point->lat)
                && $point->lon < ($b->lon - $a->lon) * ($point->lat - $a->lat) / ($b->lat - $a->lat) + $a->lon) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    /** The haversine distance in km, unrounded, on the sphere of WP-84's `ShownPoint`. */
    public static function km(GeoPoint $a, GeoPoint $b): float
    {
        return ShownPoint::metres($a, $b) / 1000;
    }
}
