<?php

use App\Models\HarvestedMedian;
use App\Services\Owner\Data\OwnerListingForm;
use App\Services\Owner\DemandMatcher;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Data\GeoPoint;
use Database\Factories\RadarFactory;
use Tests\TestCase;

/*
 * WP-84 part B: the demand rule against WP-86's table of `NativeListingFilter` — each key at its edges, unknown values
 * against set keys, the tenant mapping, and polygons around the shown point, never the true point.
 */

uses(TestCase::class);

/** @param  array<string, mixed>  $overrides */
function demandFilters(array $overrides = []): SearchFilters
{
    return SearchFilters::fromNormalised([...RadarFactory::DEFAULT_FILTERS, ...$overrides]);
}

/** @param  array<string, mixed>  $overrides */
function demandForm(array $overrides = []): OwnerListingForm
{
    return OwnerListingForm::fromArray([
        'city' => 'tashkent', 'district_code' => 'yunusobod', 'landmark' => null, 'lat' => 41.36, 'lon' => 69.28,
        'room' => false, 'rooms' => 2, 'area_m2' => 55.0, 'floor' => 3, 'floors_total' => 9, 'price' => 600, 'currency' => 'USD',
        'renovation' => 'euro', 'furniture' => true, 'tenants' => [], 'pets' => true, 'description' => null, ...$overrides,
    ]);
}

const DEMAND_SHOWN = [41.36, 69.28];

function demandMatches(array $filters, array $form = [], ?GeoPoint $shown = new GeoPoint(DEMAND_SHOWN[0], DEMAND_SHOWN[1]), ?HarvestedMedian $median = null): bool
{
    return DemandMatcher::matches(demandFilters($filters), demandForm($form), $shown, $median);
}

it('decides each key at its edges', function (array $filters, array $form, bool $matches): void {
    expect(demandMatches($filters, $form))->toBe($matches);
})->with([
    'the defaults' => [[], [], true],
    'another city' => [['city' => 'samarkand'], [], false],
    'sale' => [['deal' => 'sale'], [], false],
    'a flat for rooms' => [['types' => ['room']], [], false],
    'a room for rooms' => [['types' => ['room']], ['room' => true, 'rooms' => null], true],
    'a room for flats' => [[], ['room' => true, 'rooms' => null], false],
    'a house' => [['types' => ['house']], [], false],
    'its district' => [['districts' => ['chilonzor', 'yunusobod']], [], true],
    'another district' => [['districts' => ['chilonzor']], [], false],
    'no district' => [['districts' => ['yunusobod']], ['district_code' => null], false],
    'zones' => [['zones' => ['center']], [], false],
    'near metro' => [['near_metro' => true], [], false],
    'appliances' => [['appliances' => ['ac']], [], false],
    'rooms_min at the rooms' => [['rooms_min' => 2], [], true],
    'rooms_min above' => [['rooms_min' => 3], [], false],
    'rooms_max at the rooms' => [['rooms_max' => 2], [], true],
    'rooms_max below' => [['rooms_max' => 1], [], false],
    'rooms_max 4 is open' => [['rooms_max' => 4], ['rooms' => 5], true],
    'a room counts as 1' => [['types' => ['room'], 'rooms_min' => 2], ['room' => true, 'rooms' => null], false],
    'unknown rooms and a bound' => [['rooms_min' => 1], ['rooms' => null], false],
    'price_min at the price' => [['price_min' => 600], [], true],
    'price_min above' => [['price_min' => 601], [], false],
    'price_max at the price' => [['price_max' => 600], [], true],
    'price_max below' => [['price_max' => 599], [], false],
    'no price and a bound' => [['price_max' => 700], ['price' => null], false],
    'a UZS price is not converted here' => [['price_max' => 700], ['currency' => 'UZS'], false],
    'area_min at the area' => [['area_min' => 55], [], true],
    'area_max below' => [['area_max' => 54], [], false],
    'no area and a bound' => [['area_min' => 10], ['area_m2' => null], false],
    'furnished' => [['furnished' => true], [], true],
    'unfurnished asked' => [['furnished' => false], [], false],
    'furniture unknown' => [['furnished' => true], ['furniture' => null], false],
    'its renovation' => [['renovation' => ['euro']], [], true],
    'another renovation' => [['renovation' => ['cosmetic']], [], false],
    'not first on the second floor' => [['floor_not_first' => true], ['floor' => 2], true],
    'not first on the first floor' => [['floor_not_first' => true], ['floor' => 1], false],
    'not last below the top' => [['floor_not_last' => true], ['floor' => 8], true],
    'not last at the top' => [['floor_not_last' => true], ['floor' => 9], false],
    'not last without floors_total' => [['floor_not_last' => true], ['floors_total' => null], false],
    'pets with pets' => [['pets' => true], [], true],
    'pets_only with pets' => [['pets_only' => true], [], true],
    'pets without' => [['pets' => true], ['pets' => false], false],
    'pets unknown' => [['pets_only' => true], ['pets' => null], false],
    'family to anyone' => [['tenant' => 'family'], [], true],
    'family to family' => [['tenant' => 'family'], ['tenants' => ['family']], true],
    'men to boys' => [['tenant' => 'men'], ['tenants' => ['boys']], true],
    'women to girls' => [['tenant' => 'women'], ['tenants' => ['girls', 'students']], true],
    'men to girls' => [['tenant' => 'men'], ['tenants' => ['girls']], false],
    'posted_days' => [['posted_days' => 1], [], true],
    'below median without a median' => [['below_median' => true], [], false],
]);

it('takes below_median only under the harvested median', function (int $median, bool $matches): void {
    expect(demandMatches(['below_median' => true], [], median: new HarvestedMedian(['value_usd' => $median])))->toBe($matches);
})->with([
    'above the price' => [601, true],
    'at the price' => [600, false],
]);

it('matches a polygon around the shown point whatever the true point, never one around the true point alone', function (): void {
    $aroundShown = [[41.35, 69.27], [41.37, 69.27], [41.37, 69.29], [41.35, 69.29]];
    $aroundTrue = [[41.30, 69.20], [41.31, 69.20], [41.31, 69.21], [41.30, 69.21]];
    $trueInside = ['lat' => 41.305, 'lon' => 69.205];

    expect(demandMatches(['polygon' => $aroundShown], $trueInside))->toBeTrue()
        ->and(demandMatches(['polygon' => $aroundShown], ['lat' => 41.0, 'lon' => 69.0]))->toBeTrue()
        ->and(demandMatches(['polygon' => $aroundTrue], $trueInside))->toBeFalse()
        ->and(demandMatches(['polygon' => $aroundShown], shown: null))->toBeFalse()
        ->and(demandMatches(['polygon' => [[41.35, 69.27], [41.37, 69.28], [41.35, 69.29]]], shown: new GeoPoint(41.364, 69.271)))->toBeFalse();
});
