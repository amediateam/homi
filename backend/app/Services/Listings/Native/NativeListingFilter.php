<?php

namespace App\Services\Listings\Native;

use App\Enums\Deal;
use App\Enums\PropertyType;
use App\Enums\Tenant;
use App\Services\Search\SearchCities;
use App\Services\Search\SearchFilters;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

/**
 * The 25 filter keys on a native row (WP-86, "Filters on native rows"), after `SearchFiltersNormaliser`. Pure apart from
 * the config it reads (`owner.renovation_map`, `filters.city_covers`). The table:
 *
 * - `city`: the row's, or a region that covers it (`SearchCities`); `deal` only `rent_long` (the cabinet is long-term
 *   rent only); `owner` any value (HOMI's votes hold a realtor's listing, WP-84, and the overlay applies its marks after
 *   the merge); `market` is stripped for rent.
 * - `types`: `apartment` takes a flat (`room: false`), `room` a room; `house`, `commercial`, `land` never.
 * - `districts`: the row's district; `zones`, `near_metro` and `appliances`, when set, never match (no zone map, no
 *   station list, no appliances in the cabinet's form).
 * - `rooms_min` / `rooms_max`: the rooms, a room counting as 1; a `rooms_max` of 4 or more is open.
 * - `price_min` / `price_max`: `price_usd`; `area_min` / `area_max` (DEC-62): `area_m2`; `furnished`: `furniture`;
 *   `renovation`: the row's code through `owner.renovation_map`; `floor_not_first` (`floor ≤ 1` is first),
 *   `floor_not_last` (`floor = floors_total` is last). An unknown value never matches a set key.
 * - `posted_days`: published within that many days of now.
 * - `pets` and `pets_only`: `pets: true` matches both. `tenant`: `family` ↔ `family`, `men` ↔ `boys`, `women` ↔ `girls`;
 *   an empty `tenants` (anyone) matches every tenant.
 * - `below_median`: the verdict's delta is negative; without a median never, and a room never (it has no verdict).
 * - `polygon`: the shown point lies inside it (`NativeGeometry::contains()`), never the true point (SEC-REQ-052).
 *
 * WP-84's `DemandMatcher` answers the same table for `GET /owner/demand` (`FilterAgreementTest`); it differs only where
 * the form is not yet published: it has no `posted_days` and reads a price only from a `USD` form.
 */
final class NativeListingFilter
{
    public static function matches(SearchFilters $filters, NativeRow $row, ?CarbonImmutable $now = null): bool
    {
        $rooms = $row->roomsCounted();

        return in_array($row->city, SearchCities::of($filters), true)
            && $filters->deal === Deal::RentLong
            && in_array($row->room ? PropertyType::Room : PropertyType::Apartment, $filters->types, true)
            && ($filters->districts === [] || ($row->districtCode !== null && in_array($row->districtCode, $filters->districts, true)))
            && $filters->zones === [] && ! $filters->nearMetro && $filters->appliances === []
            && ($filters->roomsMin === null || ($rooms !== null && $rooms >= $filters->roomsMin))
            && ($filters->roomsMax === null || $filters->roomsMax >= 4 || ($rooms !== null && $rooms <= $filters->roomsMax))
            && self::within($row->priceUsd, $filters->priceMin, $filters->priceMax)
            && self::within($row->areaM2, $filters->areaMin, $filters->areaMax)
            && ($filters->furnished === null || $row->furniture === $filters->furnished)
            && ($filters->renovation === [] || array_intersect(self::renovations($row->renovation), $filters->renovation) !== [])
            && (! $filters->floorNotFirst || ($row->floor !== null && $row->floor > 1))
            && (! $filters->floorNotLast || ($row->floor !== null && $row->floorsTotal !== null && $row->floor !== $row->floorsTotal))
            && (! ($filters->pets || $filters->petsOnly) || $row->pets === true)
            && ($filters->tenant === null || $row->tenants === [] || in_array(self::tenant($filters->tenant), $row->tenants, true))
            && (! $filters->belowMedian || ($row->delta !== null && $row->delta < 0))
            && ($filters->postedDays === null || ($row->publishedAt !== null && $row->publishedAt->greaterThanOrEqualTo(($now ?? CarbonImmutable::now())->subDays($filters->postedDays))))
            && ($filters->polygon === null || ($row->shown !== null && NativeGeometry::contains($row->shown, $filters->polygon)));
    }

    /**
     * The long-rent codes a cabinet renovation code matches (`owner.renovation_map`); none for an unknown code.
     *
     * @return list<string>
     */
    public static function renovations(?string $code): array
    {
        if ($code === null) {
            return [];
        }

        $map = Config::array('owner.renovation_map');
        $codes = $map[$code] ?? [];

        return is_array($codes) ? array_values(array_filter($codes, is_string(...))) : [];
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
}
