<?php

use App\Enums\ListingSort;
use App\Models\User;
use App\Services\Listings\OwnerListingMerge;
use App\Services\Sources\SourceManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LegacyFixtures;
use Tests\Support\NativeListings;

/*
 * WP-86, test 13 (RK-27): the `stub` driver is never wrapped — with the features on `stub` and a real native row in
 * the database the feed holds the stub catalogue's own native entries only; with the features on `legacy` no stub
 * native number appears.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake();
    config(['legacy.media.public_url' => LegacyFixtures::MEDIA, 'legacy.rate.per_second' => 1000]);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'UTC'));
    Sanctum::actingAs(User::factory()->create(), ['app:read']);
    NativeListings::publish(['number' => 10000601]);
});

/** The stub catalogue's native entries of the default search (WP-80). */
const STUB_NATIVES = [10000001, 10000002, 10000003, 10000004, 10000005, 10000006, 10000007, 10000008];

function stubOn(): void
{
    foreach (NativeListings::FEATURES as $method) {
        Feature::globally()->activate("source.listings.{$method}", ['everyone' => 'stub']);
    }
}

/** @return list<int> every number of the default feed and map */
function stubNumbers(): array
{
    $feed = test()->getJson('/api/v1/listings?city=tashkent&deal=rent_long&limit=50')->assertOk()->json('data');
    $map = test()->getJson('/api/v1/listings/map?city=tashkent&deal=rent_long')->assertOk()->json('data.points');

    return [...array_column($feed, 'number'), ...array_column($map, 'number')];
}

it('answers the stub catalogue alone on the stub driver, never the real native row', function (): void {
    stubOn();

    $numbers = stubNumbers();
    $natives = array_values(array_unique(array_filter($numbers, fn (int $number): bool => $number >= 10000000)));

    expect($natives)->not->toBe([])
        ->and(array_diff($natives, STUB_NATIVES))->toBe([])
        ->and($numbers)->not->toContain(10000601)
        ->and(app(SourceManager::class)->listings('source.listings.feed', NativeListings::context())->source)->not->toBeInstanceOf(OwnerListingMerge::class);
    $this->getJson('/api/v1/listings/10000601')->assertNotFound();
});

it('answers the real native row and no stub native number on the legacy driver', function (): void {
    NativeListings::onLegacy();
    NativeListings::legacyFeed([NativeListings::legacyItem(100201, ListingSort::New, now()->subHour()->getTimestamp())]);

    $numbers = stubNumbers();

    expect($numbers)->toContain(10000601)
        ->and(array_intersect($numbers, STUB_NATIVES))->toBe([]);
    $this->getJson('/api/v1/listings/10000001')->assertNotFound()->assertJsonPath('code', 'not_found');
});
