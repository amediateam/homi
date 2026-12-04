<?php

namespace App\Services\Owner\Contracts;

use App\Services\Owner\Data\OwnerPlace;
use App\Services\Sources\Data\GeoPoint;

/**
 * City and district of a point from HOMI's own boundaries (WP-84, DEC-79), and the point check of the owner form
 * (LB-APP-063). `PostgisPlaceLookup` asks PostGIS; the Feature suites bind a fake over the synthetic boundaries of
 * `resources/fixtures/geo/boundaries.test.geojson`, whatever their database. There is no IP lookup (DEV-061).
 */
interface PlaceLookup
{
    /** The city whose polygon covers the point and the district of that city that covers it; either `null`. */
    public function at(GeoPoint $point): OwnerPlace;

    /** Whether the point lies inside the country's polygon and, with a city, inside the polygon of `$city`. */
    public function inside(GeoPoint $point, ?string $city): bool;

    /** Whether boundaries are loaded at all: a country and at least one city. */
    public function loaded(): bool;
}
