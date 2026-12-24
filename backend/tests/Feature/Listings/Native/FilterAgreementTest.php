<?php

use App\Enums\Currency;
use App\Models\HarvestedMedian;
use App\Models\OwnerListing;
use App\Services\Listings\Native\NativeListingFilter;
use App\Services\Listings\Native\NativeRow;
use App\Services\Owner\Data\OwnerListingForm;
use App\Services\Owner\DemandMatcher;
use App\Services\Search\SearchFilters;
use Database\Factories\RadarFactory;
use Illuminate\Support\Facades\Http;
use Tests\Support\NativeFilterCases;

/*
 * WP-86 "Filters on native rows": the feed's `NativeListingFilter` and WP-84's `DemandMatcher` answer the same table, so
 * the demand count of `GET /owner/demand` agrees with what the feed will show once a flat is published.
 *
 * The legitimate differences are not in the shared table: `posted_days` always matches in `DemandMatcher` (the flat is
 * about to be published) and is a real window in the feed; a price is read only from a `USD` form in `DemandMatcher` (the
 * caller converts a `UZS` one) while a row carries its `price_usd`; `below_median` reads a price against the harvested
 * median there and the stored verdict's delta here (the cases give both, at the same sign); `market` is stripped for rent.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
});

/** The form a row came from. */
function agreementForm(NativeRow $row): OwnerListingForm
{
    return OwnerListingForm::fromArray([
        'city' => $row->city, 'district_code' => $row->districtCode, 'landmark' => $row->landmark,
        'lat' => NativeFilterCases::SHOWN[0], 'lon' => NativeFilterCases::SHOWN[1], 'room' => $row->room, 'rooms' => $row->rooms,
        'area_m2' => $row->areaM2, 'floor' => $row->floor, 'floors_total' => $row->floorsTotal, 'price' => $row->priceUsd,
        'currency' => Currency::Usd->value, 'renovation' => $row->renovation, 'furniture' => $row->furniture,
        'tenants' => $row->tenants, 'pets' => $row->pets, 'description' => $row->description,
    ]);
}

/** The harvested median a delta stands for against a price of $600: a negative delta is a dearer median. */
function agreementMedian(NativeRow $row): ?HarvestedMedian
{
    if ($row->delta === null) {
        return null;
    }

    return (new HarvestedMedian)->forceFill([
        'city' => 'tashkent', 'district_code' => 'yunusobod', 'rooms' => 2, 'deal' => 'rent_long',
        'value_usd' => $row->delta < 0 ? 700 : ($row->delta > 0 ? 500 : 600), 'n' => 10, 'updated' => now(),
    ]);
}

it('answers each case alike in the feed and in the demand count', function (array $filters, array $rowOverrides, bool $matches): void {
    $filters = SearchFilters::fromNormalised([...RadarFactory::DEFAULT_FILTERS, ...$filters]);
    $row = NativeFilterCases::row($rowOverrides);

    expect(NativeListingFilter::matches($filters, $row))->toBe($matches)
        ->and(DemandMatcher::matches($filters, agreementForm($row), $row->shown, agreementMedian($row)))->toBe($matches);
})->with(NativeFilterCases::cases());

it('differs on posted_days only: the demand count always takes the flat', function (): void {
    $filters = SearchFilters::fromNormalised([...RadarFactory::DEFAULT_FILTERS, 'posted_days' => 1]);
    $row = NativeFilterCases::row(['publishedAt' => now()->subDays(5)->toImmutable()]);

    expect(NativeListingFilter::matches($filters, $row))->toBeFalse()
        ->and(DemandMatcher::matches($filters, agreementForm($row), $row->shown))->toBeTrue();
});

it('finds a room under the median in neither: medians are of whole flats', function (): void {
    $median = HarvestedMedian::factory()->make(['city' => 'tashkent', 'district_code' => 'chilonzor', 'rooms' => 1, 'value_usd' => 700]);
    $room = OwnerListing::factory()->active()->create(['room' => true, 'rooms' => null]);
    $flat = OwnerListing::factory()->active()->create(['rooms' => 1]);
    $answers = function (OwnerListing $listing, string $type) use ($median): array {
        $filters = SearchFilters::fromNormalised([...RadarFactory::DEFAULT_FILTERS, 'types' => [$type], 'below_median' => true]);
        $row = NativeRow::from($listing, [], $median);

        return [NativeListingFilter::matches($filters, $row), DemandMatcher::matches($filters, agreementForm($row), $row->shown, $median)];
    };

    expect($answers($flat, 'apartment'))->toBe([true, true])
        ->and($answers($room, 'room'))->toBe([false, false]);
});
