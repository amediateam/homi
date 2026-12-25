<?php

use App\Enums\ListingSort;
use App\Models\HarvestedMedian;
use App\Services\Listings\Native\NativeListingSource;
use App\Services\Sources\Data\GeoPoint;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\Data\MapPoint;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Laravel\Pennant\Feature;
use Tests\Support\NativeListings;

/*
 * WP-99, DEC-156: a search of the whole Andijan region takes the listings of the city of Andijan, an entry of its own in
 * the reference. Each keeps what follows from its own city: the distance to the centre and the median.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->travelTo('2026-12-26 12:00:00');
    $this->artisan('reference:load')->assertSuccessful();
    Feature::globally()->activate('source.reference', ['everyone' => 'native']);
    Feature::flushCache();
    $this->source = app(NativeListingSource::class);

    HarvestedMedian::factory()->create(['city' => 'andijan', 'district_code' => '', 'rooms' => 2, 'value_usd' => 500]);
    NativeListings::publish(['number' => 10000901, 'city' => 'andijan', 'district_code' => null, 'shown_location' => new GeoPoint(40.7821, 72.3442), 'rooms' => 2, 'price' => 400, 'price_usd' => 400, 'published_at' => now()->subHours(2)]);
    NativeListings::publish(['number' => 10000902, 'city' => 'andijan_region', 'district_code' => 'asaka', 'shown_location' => new GeoPoint(40.6415, 72.2387), 'rooms' => 2, 'price' => 400, 'price_usd' => 400, 'published_at' => now()->subHour()]);
    NativeListings::publish(['number' => 10000903, 'published_at' => now()->subHour()]);
});

it('shows the city in the feed, the count and the map of its region, each listing by its own city', function (): void {
    $filters = NativeListings::filters(['city' => 'andijan_region']);
    $items = $this->source->feedItems($filters, ListingSort::New, NativeListings::context());

    expect(array_map(fn (ListingSummary $item): int => $item->number, $items))->toBe([10000902, 10000901])
        ->and($items[0]->districtCode)->toBe('asaka')
        ->and($items[1]->centerKm)->toBeLessThan(1.0)
        ->and($this->source->count($filters))->toBe(2)
        ->and(array_map(fn (MapPoint $point): int => $point->number, $this->source->points($filters, NativeListings::context())))->toBe([10000902, 10000901])
        ->and($this->source->count(NativeListings::filters(['city' => 'andijan_region', 'below_median' => true])))->toBe(1);
});

it('leaves the region out of the city, and the city out of a district of the region', function (): void {
    expect($this->source->count(NativeListings::filters(['city' => 'andijan'])))->toBe(1)
        ->and($this->source->count(NativeListings::filters(['city' => 'andijan_region', 'districts' => ['asaka']])))->toBe(1);
});

it('covers only cities of the reference that are no region, by a region', function (): void {
    $regions = array_column(File::json(resource_path('reference/reference.json'))['cities'], 'is_region', 'code');

    foreach (config('filters.city_covers') as $region => $cities) {
        expect($regions[$region] ?? null)->toBeTrue($region);

        foreach ($cities as $city) {
            expect($regions[$city] ?? null)->toBeFalse($city);
        }
    }
});
