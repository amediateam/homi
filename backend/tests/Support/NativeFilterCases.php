<?php

namespace Tests\Support;

use App\Enums\ContactMode;
use App\Enums\Currency;
use App\Enums\OwnerListingStatus;
use App\Services\Listings\Native\NativeRow;
use App\Services\Sources\Data\GeoPoint;

/**
 * The table of WP-86 "Filters on native rows", shared by `NativeListingFilterTest` and `FilterAgreementTest`, which runs it
 * through WP-84's `DemandMatcher` as well: each filter key alone, on a row that matches and on one that does not.
 *
 * A case is `[filter overrides over RadarFactory::DEFAULT_FILTERS, row overrides over row(), whether the row matches]`.
 * `posted_days` and `market` are not here: `DemandMatcher` always takes the first, and the normaliser strips the second.
 */
final class NativeFilterCases
{
    /** The shown point of a row, inside `AROUND_SHOWN`. */
    public const array SHOWN = [41.36, 69.28];

    /** A square around the shown point. */
    public const array AROUND_SHOWN = [[41.35, 69.27], [41.37, 69.27], [41.37, 69.29], [41.35, 69.29]];

    /** A square around another place. */
    public const array AROUND_ELSEWHERE = [[41.30, 69.20], [41.31, 69.20], [41.31, 69.21], [41.30, 69.21]];

    /**
     * A row of the default form (a 2-room flat in Yunusabad at $600), by the names of `NativeRow`'s constructor.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function row(array $overrides = []): NativeRow
    {
        return new NativeRow(...[
            'number' => 10000001, 'id' => 'native-row', 'userId' => 1, 'status' => OwnerListingStatus::Active, 'listed' => true,
            'city' => 'tashkent', 'districtCode' => 'yunusobod', 'landmark' => null, 'shown' => new GeoPoint(self::SHOWN[0], self::SHOWN[1]),
            'room' => false, 'rooms' => 2, 'floor' => 3, 'floorsTotal' => 9, 'areaM2' => 55.0, 'price' => 600, 'currency' => Currency::Usd,
            'priceUsd' => 600, 'renovation' => 'euro', 'furniture' => true, 'pets' => true, 'tenants' => [], 'description' => null,
            'contactMode' => ContactMode::Request, 'publishedAt' => now()->subDay()->toImmutable(), 'photos' => [], 'median' => null,
            'delta' => null, 'tone' => null,
            ...$overrides,
        ]);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>, 2: bool}>
     */
    public static function cases(): array
    {
        return [
            'the defaults' => [[], [], true],

            'its city' => [['city' => 'samarkand'], ['city' => 'samarkand'], true],
            'another city' => [['city' => 'samarkand'], [], false],
            'a row without a city' => [[], ['city' => null], false],
            'the whole region takes the city inside it (DEC-156)' => [['city' => 'andijan_region'], ['city' => 'andijan', 'districtCode' => null], true],
            'the city does not take its region' => [['city' => 'andijan'], ['city' => 'andijan_region', 'districtCode' => 'asaka'], false],
            'a district of the region leaves the city out' => [['city' => 'andijan_region', 'districts' => ['asaka']], ['city' => 'andijan', 'districtCode' => 'asaka'], false],
            'the region of Tashkent does not take the city' => [['city' => 'tashkent_region'], [], false],

            'sale' => [['deal' => 'sale'], [], false],
            'daily rent' => [['deal' => 'rent_daily'], [], false],

            'owner any' => [['owner' => 'any'], [], true],
            'owner no_agents' => [['owner' => 'no_agents'], [], true],
            'owners only' => [['owner' => 'owners'], [], true],

            'a flat for flats' => [['types' => ['apartment']], [], true],
            'a flat for rooms' => [['types' => ['room']], [], false],
            'a room for rooms' => [['types' => ['room']], ['room' => true, 'rooms' => null], true],
            'a room for flats' => [['types' => ['apartment']], ['room' => true, 'rooms' => null], false],
            'a flat for flats and rooms' => [['types' => ['apartment', 'room']], [], true],
            'a room for flats and rooms' => [['types' => ['apartment', 'room']], ['room' => true, 'rooms' => null], true],
            'a house' => [['types' => ['house']], [], false],
            'a house or a flat' => [['types' => ['house', 'apartment']], [], true],
            'commercial' => [['types' => ['commercial']], [], false],
            'land' => [['types' => ['land']], ['room' => true], false],

            'its district' => [['districts' => ['chilonzor', 'yunusobod']], [], true],
            'another district' => [['districts' => ['chilonzor']], [], false],
            'no district on the row' => [['districts' => ['yunusobod']], ['districtCode' => null], false],
            'no district asked, none on the row' => [['districts' => []], ['districtCode' => null], true],

            'zones' => [['zones' => ['center']], [], false],
            'near metro' => [['near_metro' => true], [], false],
            'appliances' => [['appliances' => ['ac']], [], false],

            'rooms_min at the rooms' => [['rooms_min' => 2], [], true],
            'rooms_min below the rooms' => [['rooms_min' => 1], [], true],
            'rooms_min above the rooms' => [['rooms_min' => 3], [], false],
            'rooms_min and unknown rooms' => [['rooms_min' => 1], ['rooms' => null], false],
            'a room counts as 1 for rooms_min 1' => [['types' => ['room'], 'rooms_min' => 1], ['room' => true, 'rooms' => null], true],
            'a room counts as 1 for rooms_min 2' => [['types' => ['room'], 'rooms_min' => 2], ['room' => true, 'rooms' => null], false],
            'a room counts as 1 whatever its rooms' => [['types' => ['room'], 'rooms_min' => 2], ['room' => true, 'rooms' => 3], false],
            'rooms_max at the rooms' => [['rooms_max' => 2], [], true],
            'rooms_max below the rooms' => [['rooms_max' => 1], [], false],
            'rooms_max 3 above the rooms' => [['rooms_max' => 3], [], true],
            'rooms_max 3 below six' => [['rooms_max' => 3], ['rooms' => 6], false],
            'rooms_max 4 is open' => [['rooms_max' => 4], ['rooms' => 6], true],
            'rooms_max 5 is open' => [['rooms_max' => 5], ['rooms' => 6], true],
            'rooms_max 4 and unknown rooms' => [['rooms_max' => 4], ['rooms' => null], true],
            'rooms_max 2 and unknown rooms' => [['rooms_max' => 2], ['rooms' => null], false],
            'a room within rooms_max 1' => [['types' => ['room'], 'rooms_max' => 1], ['room' => true, 'rooms' => null], true],
            'rooms between the bounds' => [['rooms_min' => 2, 'rooms_max' => 3], ['rooms' => 3], true],
            'rooms outside the bounds' => [['rooms_min' => 2, 'rooms_max' => 3], ['rooms' => 1], false],

            'price_min at the price' => [['price_min' => 600], [], true],
            'price_min above the price' => [['price_min' => 601], [], false],
            'price_max at the price' => [['price_max' => 600], [], true],
            'price_max below the price' => [['price_max' => 599], [], false],
            'a price between the bounds' => [['price_min' => 500, 'price_max' => 700], [], true],
            'a price outside the bounds' => [['price_min' => 700, 'price_max' => 800], [], false],
            'price_max and no price' => [['price_max' => 700], ['priceUsd' => null], false],
            'price_min and no price' => [['price_min' => 100], ['priceUsd' => null], false],
            'no bound and no price' => [[], ['priceUsd' => null], true],

            'area_min at the area' => [['area_min' => 55], [], true],
            'area_min above the area' => [['area_min' => 56], [], false],
            'area_max at the area' => [['area_max' => 55], [], true],
            'area_max below the area' => [['area_max' => 54], [], false],
            'area_max over a fractional area' => [['area_max' => 55], ['areaM2' => 55.5], false],
            'an area between the bounds' => [['area_min' => 40, 'area_max' => 70], [], true],
            'area_min and no area' => [['area_min' => 10], ['areaM2' => null], false],
            'area_max and no area' => [['area_max' => 100], ['areaM2' => null], false],
            'no bound and no area' => [[], ['areaM2' => null], true],

            'furnished for furniture' => [['furnished' => true], [], true],
            'unfurnished for furniture' => [['furnished' => false], [], false],
            'furnished for none' => [['furnished' => true], ['furniture' => false], false],
            'unfurnished for none' => [['furnished' => false], ['furniture' => false], true],
            'furnished and unknown' => [['furnished' => true], ['furniture' => null], false],
            'unfurnished and unknown' => [['furnished' => false], ['furniture' => null], false],
            'furnished unset and unknown' => [['furnished' => null], ['furniture' => null], true],

            'its renovation' => [['renovation' => ['euro']], [], true],
            'one of its renovations' => [['renovation' => ['cosmetic', 'euro']], [], true],
            'another renovation' => [['renovation' => ['cosmetic']], [], false],
            'a renovation and none on the row' => [['renovation' => ['euro']], ['renovation' => null], false],
            'no renovation asked, none on the row' => [['renovation' => []], ['renovation' => null], true],

            'not first on the second floor' => [['floor_not_first' => true], ['floor' => 2], true],
            'not first on the first floor' => [['floor_not_first' => true], ['floor' => 1], false],
            'not first on the ground floor' => [['floor_not_first' => true], ['floor' => 0], false],
            'not first without a floor' => [['floor_not_first' => true], ['floor' => null], false],
            'first allowed on the first floor' => [['floor_not_first' => false], ['floor' => 1], true],

            'not last below the top' => [['floor_not_last' => true], ['floor' => 8], true],
            'not last at the top' => [['floor_not_last' => true], ['floor' => 9], false],
            'not last without floors_total' => [['floor_not_last' => true], ['floorsTotal' => null], false],
            'not last without a floor' => [['floor_not_last' => true], ['floor' => null], false],
            'last allowed at the top' => [['floor_not_last' => false], ['floor' => 9], true],

            'pets for pets' => [['pets' => true], [], true],
            'pets_only for pets' => [['pets_only' => true], [], true],
            'pets for none' => [['pets' => true], ['pets' => false], false],
            'pets_only for none' => [['pets_only' => true], ['pets' => false], false],
            'pets for unknown' => [['pets' => true], ['pets' => null], false],
            'pets_only for unknown' => [['pets_only' => true], ['pets' => null], false],
            'no pets asked, none on the row' => [['pets' => false, 'pets_only' => false], ['pets' => false], true],

            'family for anyone' => [['tenant' => 'family'], ['tenants' => []], true],
            'family for family' => [['tenant' => 'family'], ['tenants' => ['family']], true],
            'family for family and students' => [['tenant' => 'family'], ['tenants' => ['students', 'family']], true],
            'family for men only' => [['tenant' => 'family'], ['tenants' => ['boys']], false],
            'men for boys' => [['tenant' => 'men'], ['tenants' => ['boys']], true],
            'men for girls' => [['tenant' => 'men'], ['tenants' => ['girls']], false],
            'men for family' => [['tenant' => 'men'], ['tenants' => ['family']], false],
            'men for anyone' => [['tenant' => 'men'], ['tenants' => []], true],
            'women for girls' => [['tenant' => 'women'], ['tenants' => ['girls', 'students']], true],
            'women for boys' => [['tenant' => 'women'], ['tenants' => ['boys']], false],
            'women for anyone' => [['tenant' => 'women'], ['tenants' => []], true],
            'no tenant asked, a row for girls' => [['tenant' => null], ['tenants' => ['girls']], true],

            'below the median' => [['below_median' => true], ['delta' => -0.05], true],
            'above the median' => [['below_median' => true], ['delta' => 0.05], false],
            'at the median' => [['below_median' => true], ['delta' => 0.0], false],
            'below_median without a verdict' => [['below_median' => true], ['delta' => null], false],
            'below_median without a price' => [['below_median' => true], ['priceUsd' => null, 'delta' => null], false],
            'below_median off, above the median' => [['below_median' => false], ['delta' => 0.05], true],

            'a polygon around the shown point' => [['polygon' => self::AROUND_SHOWN], [], true],
            'a polygon around another place' => [['polygon' => self::AROUND_ELSEWHERE], [], false],
            'a polygon and no shown point' => [['polygon' => self::AROUND_SHOWN], ['shown' => null], false],
            'a polygon of a triangle that misses the point' => [['polygon' => [[41.35, 69.27], [41.37, 69.28], [41.35, 69.29]]], ['shown' => new GeoPoint(41.364, 69.271)], false],
            'no polygon and no shown point' => [['polygon' => null], ['shown' => null], true],

            'several keys together' => [
                ['districts' => ['yunusobod'], 'rooms_min' => 2, 'price_max' => 700, 'furnished' => true, 'tenant' => 'family', 'polygon' => self::AROUND_SHOWN],
                [],
                true,
            ],
            'several keys, one off' => [
                ['districts' => ['yunusobod'], 'rooms_min' => 2, 'price_max' => 500, 'furnished' => true, 'tenant' => 'family', 'polygon' => self::AROUND_SHOWN],
                [],
                false,
            ],
        ];
    }
}
