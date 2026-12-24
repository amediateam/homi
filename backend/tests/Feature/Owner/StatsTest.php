<?php

use App\Models\Favorite;
use App\Models\HarvestedMedian;
use App\Models\ListingView;
use App\Models\OwnerListing;
use App\Models\OwnerListingOpen;
use App\Models\RadarDelivery;
use App\Models\User;
use App\Services\Listings\ViewRecorder;
use App\Services\Owner\OwnerStats;
use App\Services\Sources\Data\ListingDetails;
use Carbon\CarbonImmutable;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ListingArrays;

/*
 * WP-84 part B, "Stats of a listing": `null` for a draft; opens, favourites and deliveries by the number; the last
 * seven days of opens in Asia/Tashkent, today last; whole days listed.
 */

it('gives a draft no stats and a published listing its counts by number', function (): void {
    $this->travelTo(now('Asia/Tashkent')->setTime(12, 0));
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    $draft = OwnerListing::factory()->for($user)->create();
    $listing = OwnerListing::factory()->for($user)->active()->create(['number' => 10000777, 'published_at' => now()->subDays(3)]);

    ListingView::factory()->count(2)->create(['listing_number' => 10000777]);
    ListingView::factory()->create(['listing_number' => 10000778]);
    Favorite::factory()->create(['listing_number' => 10000777]);
    RadarDelivery::factory()->create(['listing_number' => 10000777]);
    OwnerListingOpen::factory()->for($listing, 'listing')->create(['day' => now('Asia/Tashkent')->subDays(6)->toDateString(), 'opens' => 4]);
    OwnerListingOpen::factory()->for($listing, 'listing')->create(['day' => now('Asia/Tashkent')->subDays(7)->toDateString(), 'opens' => 9]);
    OwnerListingOpen::factory()->for($listing, 'listing')->create(['day' => now('Asia/Tashkent')->toDateString(), 'opens' => 2]);

    $this->getJson("/api/v1/owner/listings/{$draft->id}")->assertOk()->assertJsonPath('data.stats', null);
    $this->getJson("/api/v1/owner/listings/{$listing->id}")->assertOk()
        ->assertJsonPath('data.stats.opened', 2)->assertJsonPath('data.stats.favorites', 1)->assertJsonPath('data.stats.sent', 1)
        ->assertJsonPath('data.stats.daily', [4, 0, 0, 0, 0, 0, 2])->assertJsonPath('data.stats.days_listed', 3)
        ->assertJsonPath('data.stats.pending', 0)->assertJsonPath('data.stats.price_delta', null);
});

it('adds today\'s open when a native card is read, and none for a legacy number or the owner\'s own read', function (): void {
    $listing = OwnerListing::factory()->active()->create(['number' => 10000001]);
    config(['sources.native_stubs' => false]);
    $recorder = app(ViewRecorder::class);
    $reader = User::factory()->create();

    $recorder->record($reader, ListingDetails::fromArray(ListingArrays::details(['number' => 10000001])));
    $recorder->record($reader, ListingDetails::fromArray(ListingArrays::details(['number' => 10000001])));
    $recorder->record($reader, ListingDetails::fromArray(ListingArrays::details(['number' => 100012])));
    $recorder->record(User::query()->findOrFail($listing->user_id), ListingDetails::fromArray(ListingArrays::details(['number' => 10000001])));

    expect(OwnerListingOpen::query()->sole()->only(['owner_listing_id', 'opens']))->toBe(['owner_listing_id' => $listing->id, 'opens' => 2])
        ->and(app(OwnerStats::class)->for($listing->fresh() ?? $listing)?->daily[6])->toBe(2);
});

it('gives the price delta and tone against the harvested median of the district', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    $listing = OwnerListing::factory()->for($user)->active()->create(['price' => 450, 'price_usd' => 450]);
    HarvestedMedian::factory()->create(['value_usd' => 500]);

    $this->getJson("/api/v1/owner/listings/{$listing->id}")->assertOk()
        ->assertJsonPath('data.stats.price_delta', -0.1)->assertJsonPath('data.stats.price_tone', 'good');
});

it('compares a room with no median, not even the one of one-room flats', function (): void {
    HarvestedMedian::factory()->create(['rooms' => 1, 'value_usd' => 500]);
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['app:read']);
    $room = OwnerListing::factory()->for($user)->active()->create(['room' => true, 'rooms' => null, 'price' => 200, 'price_usd' => 200]);

    $this->getJson("/api/v1/owner/listings/{$room->id}")->assertOk()
        ->assertJsonPath('data.stats.price_delta', null)->assertJsonPath('data.stats.price_tone', null);
});

it('dates the seven days in Tashkent: at 23:30 UTC today is already the next day there', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-10 23:30:00', 'UTC'));
    $listing = OwnerListing::factory()->active()->create(['published_at' => CarbonImmutable::parse('2026-12-01 00:00:00', 'UTC')]);
    OwnerListingOpen::factory()->for($listing, 'listing')->create(['day' => '2026-12-11', 'opens' => 3]);
    OwnerListingOpen::factory()->for($listing, 'listing')->create(['day' => '2026-12-10', 'opens' => 5]);
    OwnerListingOpen::factory()->for($listing, 'listing')->create(['day' => '2026-12-05', 'opens' => 7]);
    OwnerListingOpen::factory()->for($listing, 'listing')->create(['day' => '2026-12-04', 'opens' => 9]);

    expect(app(OwnerStats::class)->for($listing)?->daily)->toBe([7, 0, 0, 0, 0, 5, 3]);
});

it('leaves the owner\'s own read, favourite and delivery out of the counts', function (): void {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    $listing = OwnerListing::factory()->for($user)->active()->create(['number' => 10000779]);
    ListingView::factory()->for($user)->create(['listing_number' => 10000779]);
    ListingView::factory()->create(['listing_number' => 10000779]);
    Favorite::factory()->for($user)->create(['listing_number' => 10000779]);
    RadarDelivery::factory()->create(['listing_number' => 10000779, 'user_id' => $user->id]);

    $this->getJson("/api/v1/owner/listings/{$listing->id}")->assertOk()
        ->assertJsonPath('data.stats.opened', 1)->assertJsonPath('data.stats.favorites', 0)->assertJsonPath('data.stats.sent', 0);
});
