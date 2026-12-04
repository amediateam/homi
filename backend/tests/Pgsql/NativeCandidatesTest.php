<?php

use App\Enums\ListingSort;
use App\Enums\OwnerListingStatus;
use App\Models\OwnerListing;
use App\Services\Listings\Native\NativeListingSource;
use App\Services\Sources\Data\MapPoint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\Support\NativeListings;

/*
 * WP-86, test 17: the candidate query of `NativeListingSource` on PostgreSQL with the geography columns — the listed
 * rows of the city, newest first — and the cap with its day counter and its hourly warning (RK-36).
 */

beforeEach(function (): void {
    $this->travelTo('2026-11-20 12:00:00');
    $this->source = app(NativeListingSource::class);
});

/**
 * Three listed rows of Tashkent published 3, 2 and 1 hours ago (10000801 … 10000803), and one row each of the kinds the
 * candidates leave out.
 *
 * @return list<int> the numbers of the listed rows, newest first
 */
function candidateRows(): array
{
    NativeListings::publish(['number' => 10000801, 'published_at' => now()->subHours(3)]);
    NativeListings::publish(['number' => 10000802, 'published_at' => now()->subHours(2)]);
    NativeListings::publish(['number' => 10000803, 'published_at' => now()->subHour()]);
    OwnerListing::factory()->paused()->create(['number' => 10000811, 'published_at' => now()->subMinutes(10)]);
    NativeListings::publish(['number' => 10000812, 'held_at' => now(), 'published_at' => now()->subMinutes(10)]);
    NativeListings::publish(['number' => 10000813, 'withdrawn_at' => now(), 'published_at' => now()->subMinutes(10)]);
    NativeListings::publish(['number' => 10000814, 'purged_at' => now(), 'published_at' => now()->subMinutes(10)]);
    NativeListings::publish(['number' => 10000815, 'city' => 'samarkand', 'published_at' => now()->subMinutes(10)]);
    OwnerListing::factory()->filled()->create(['status' => OwnerListingStatus::Draft, 'published_at' => null]);

    return [10000803, 10000802, 10000801];
}

it('counts the active, listed rows of the city and leaves out paused, held, withdrawn, purged and other cities', function (): void {
    candidateRows();

    expect($this->source->count(NativeListings::filters()))->toBe(3)
        ->and($this->source->count(NativeListings::filters(['city' => 'samarkand'])))->toBe(1)
        ->and($this->source->count(NativeListings::filters(['city' => 'bukhara'])))->toBe(0);
});

it('reads the shown point of the geography column and never the true one', function (): void {
    candidateRows();

    $points = $this->source->points(NativeListings::filters(), NativeListings::context());

    expect($points)->toHaveCount(3)
        ->and(array_map(fn (MapPoint $point): array => [$point->lat, $point->lon], $points))->each->toBe([41.28712, 69.20545]);
});

it('returns the candidates newest first', function (): void {
    $expected = candidateRows();

    $items = $this->source->feedItems(NativeListings::filters(), ListingSort::New, NativeListings::context());

    expect(NativeListings::numbers($items))->toBe($expected);
});

it('keeps the newest rows above native_cap, counts the day and logs one warning an hour', function (): void {
    config(['owner.merge.native_cap' => 2]);
    candidateRows();
    $counter = 'listings:native:capped:'.now()->format('Y-m-d');
    Log::spy();

    $first = $this->source->feedItems(NativeListings::filters(), ListingSort::New, NativeListings::context());

    expect(NativeListings::numbers($first))->toBe([10000803, 10000802])
        ->and(Cache::get($counter))->toBe(1);

    $second = $this->source->feedItems(NativeListings::filters(), ListingSort::New, NativeListings::context());

    expect(NativeListings::numbers($second))->toBe([10000803, 10000802])
        ->and(Cache::get($counter))->toBe(2);
    Log::shouldHaveReceived('warning')->once();

    $this->travelTo(now()->addHour()->addSecond());
    $this->source->count(NativeListings::filters());
    Log::shouldHaveReceived('warning')->twice();
});

it('counts and logs nothing while the rows fit the cap', function (): void {
    config(['owner.merge.native_cap' => 3]);
    candidateRows();
    Log::spy();

    expect($this->source->count(NativeListings::filters()))->toBe(3);

    Log::shouldNotHaveReceived('warning');
    expect(Cache::get('listings:native:capped:'.now()->format('Y-m-d')))->toBeNull();
});
