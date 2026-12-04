<?php

namespace App\Services\Owner;

use App\Enums\Currency;
use App\Enums\Deal;
use App\Enums\PropertyType;
use App\Enums\Tenant;
use App\Models\HarvestedMedian;
use App\Services\Owner\Data\OwnerListingForm;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Data\GeoPoint;

/**
 * Whether a radar's search would take an owner's flat (WP-84 part B, "Harvested medians and demand"): the in-memory rule
 * behind `GET /owner/demand`, written to WP-86's table of `NativeListingFilter` ("Filters on native rows"), which must
 * agree with it. Pure: no I/O.
 *
 * - `city` equal; `deal` only `rent_long`; `owner` any value (the flat is an owner's).
 * - `types`: `apartment` takes a flat (`room: false`), `room` a room; `house`, `commercial`, `land` never.
 * - `districts`: the form's district; `zones`, `near_metro` and `appliances`, when set, never match (no zone map, no
 *   station list, no appliances in the form); `market` is stripped for rent.
 * - `rooms_min` / `rooms_max`: the rooms, a room counting as 1; a `rooms_max` of 4 or more is open.
 * - `price_min` / `price_max`: the price in USD — only a `USD` form carries one, the caller converts a `UZS` price;
 *   `area_min` / `area_max`: `area_m2`; `furnished`: `furniture`; `renovation`: the cabinet's code (the same codes as
 *   the filter's today); `floor_not_first` (`floor ≤ 1` is first), `floor_not_last` (`floor = floors_total` is last).
 *   An unknown value never matches a set key.
 * - `pets` and `pets_only`: `pets: true` matches both. `tenant`: `family` ↔ `family`, `men` ↔ `boys`, `women` ↔ `girls`,
 *   an empty `tenants` (anyone) matches every tenant.
 * - `below_median`: the price is below the harvested median given; without one it never matches.
 * - `posted_days`: always matches, the flat is about to be published.
 * - `polygon`: the shown point lies inside it (ray casting), never the true point (SEC-REQ-052); without a shown point
 *   (`GET /owner/demand` has none) a polygon never matches.
 */
final class DemandMatcher
{
    public static function matches(SearchFilters $filters, OwnerListingForm $form, ?GeoPoint $shown, ?HarvestedMedian $median = null): bool
    {
        $rooms = $form->room ? 1 : $form->rooms;
        $price = $form->currency === Currency::Usd ? $form->price : null;

        return $filters->city === $form->city
            && $filters->deal === Deal::RentLong
            && in_array($form->room ? PropertyType::Room : PropertyType::Apartment, $filters->types, true)
            && ($filters->districts === [] || ($form->districtCode !== null && in_array($form->districtCode, $filters->districts, true)))
            && $filters->zones === [] && ! $filters->nearMetro && $filters->appliances === []
            && ($filters->roomsMin === null || ($rooms !== null && $rooms >= $filters->roomsMin))
            && ($filters->roomsMax === null || $filters->roomsMax >= 4 || ($rooms !== null && $rooms <= $filters->roomsMax))
            && self::within($price, $filters->priceMin, $filters->priceMax)
            && self::within($form->areaM2, $filters->areaMin, $filters->areaMax)
            && ($filters->furnished === null || $form->furniture === $filters->furnished)
            && ($filters->renovation === [] || ($form->renovation !== null && in_array($form->renovation, $filters->renovation, true)))
            && (! $filters->floorNotFirst || ($form->floor !== null && $form->floor > 1))
            && (! $filters->floorNotLast || ($form->floor !== null && $form->floorsTotal !== null && $form->floor !== $form->floorsTotal))
            && (! ($filters->pets || $filters->petsOnly) || $form->pets === true)
            && ($filters->tenant === null || $form->tenants === [] || in_array(self::tenant($filters->tenant), $form->tenants, true))
            && (! $filters->belowMedian || ($price !== null && $median !== null && $price < $median->value_usd))
            && ($filters->polygon === null || ($shown !== null && self::inside($shown, $filters->polygon)));
    }

    /** A value inside the bounds; an unknown value never matches a set bound. */
    private static function within(int|float|null $value, ?int $min, ?int $max): bool
    {
        if ($min === null && $max === null) {
            return true;
        }

        return $value !== null && ($min === null || $value >= $min) && ($max === null || $value <= $max);
    }

    /** The cabinet's word for the filter's tenant. */
    private static function tenant(Tenant $tenant): string
    {
        return match ($tenant) {
            Tenant::Family => 'family',
            Tenant::Men => 'boys',
            Tenant::Women => 'girls',
        };
    }

    /**
     * Ray casting with longitude as x and latitude as y; the polygon is open (its last vertex joins the first).
     *
     * @param  list<GeoPoint>  $polygon
     */
    private static function inside(GeoPoint $point, array $polygon): bool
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
}
