<?php

use App\Enums\ListingSort;
use App\Exceptions\Sources\LegacyContractError;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LegacyFixtures;
use Tests\Support\LegacyListingsHttp;
use Tests\Support\NativeListings;

/*
 * WP-86, test 15: a legacy id at or above the native floor (10 000 000) is a contract error of WP-42's translators —
 * counted under `contract_errors`, never served — in the feed and on the map, so a legacy listing can never take a
 * native number's place.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake();
    config(['legacy.media.public_url' => LegacyFixtures::MEDIA, 'legacy.rate.per_second' => 1000]);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'UTC'));
    NativeListings::onLegacy();
});

function floorContractErrors(): int
{
    return (int) Cache::get('legacy:v1:listings:counter:contract_errors:'.now()->format('Y-m-d'));
}

it('refuses a feed item at or above the floor as a contract error, counted', function (int $id): void {
    NativeListings::legacyFeed([NativeListings::legacyItem(100001, ListingSort::New, now()->getTimestamp()), ['id' => $id, 'price' => '$300/мес', 'usd' => 300]]);

    expect(fn () => NativeListings::page(ListingSort::New))->toThrow(LegacyContractError::class)
        ->and(floorContractErrors())->toBe(1);
})->with([10000000, 10000001, 99999999]);

it('serves an item just below the floor', function (): void {
    NativeListings::legacyFeed([['id' => 9999999, 'price' => '$300/мес', 'usd' => 300]]);

    expect(NativeListings::numbers(NativeListings::page(ListingSort::New)->items))->toBe([9999999])
        ->and(floorContractErrors())->toBe(0);
});

it('refuses a map point at or above the floor as a contract error, counted, and answers no point of it', function (): void {
    LegacyListingsHttp::fake(fn (Request $request): mixed => LegacyListingsHttp::path($request) === '/api/map'
        ? Http::response(['points' => [
            ['id' => 100001, 'lat' => 41.3, 'lon' => 69.2, 'label' => '$600', 'tone' => null, 'priced' => true],
            ['id' => 10000000, 'lat' => 41.31, 'lon' => 69.21, 'label' => '$500', 'tone' => null, 'priced' => true],
        ], 'total' => 2, 'with_point' => 2])
        : null);
    Sanctum::actingAs(User::factory()->create(), ['app:read']);

    $response = $this->getJson('/api/v1/listings/map?city=tashkent&deal=rent_long');

    expect($response->status())->toBeGreaterThanOrEqual(500)
        ->and($response->getContent())->not->toContain('10000000')
        ->and(floorContractErrors())->toBe(1);
});
