<?php

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LegacyFixtures;
use Tests\Support\LegacyListingsHttp;
use Tests\Support\NativeListings;

/*
 * WP-86, test 9: the map appends the native points at their shown points, with `origin: native`, and adds them to
 * `total` and `with_point` (fixtures: 24 and 23); a cut legacy answer keeps its own `with_point` plus the native count.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake();
    config(['legacy.media.public_url' => LegacyFixtures::MEDIA, 'legacy.rate.per_second' => 1000]);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'UTC'));
    NativeListings::onLegacy();
    Sanctum::actingAs(User::factory()->create(), ['app:read']);
    NativeListings::publish(['number' => 10000401]);
    NativeListings::publish(['number' => 10000402, 'published_at' => now()->subDays(3)]);
    NativeListings::publish(['number' => 10000404, 'city' => 'samarkand']);
});

it('appends the native points at their shown points and adds them to total and with_point', function (): void {
    $response = $this->getJson('/api/v1/listings/map?city=tashkent&deal=rent_long')->assertOk();
    $native = array_values(array_filter($response->json('data.points'), fn (array $point): bool => $point['number'] >= 10000000));

    $response->assertJsonPath('data.total', 26)->assertJsonPath('data.with_point', 25)->assertJsonPath('meta.source', 'legacy');
    expect(array_column($native, 'number'))->toEqualCanonicalizing([10000401, 10000402])
        ->and(array_unique(array_column($native, 'origin')))->toBe(['native'])
        ->and($native[0]['lat'])->toBe(41.28712)
        ->and($native[0]['lon'])->toBe(69.20545);
});

it('keeps a cut legacy answer\'s own with_point plus the native count', function (): void {
    LegacyListingsHttp::fake(fn (Request $request): mixed => LegacyListingsHttp::path($request) === '/api/map'
        ? Http::response(['points' => [['id' => 100001, 'lat' => 41.3, 'lon' => 69.2, 'label' => '$600', 'tone' => null, 'priced' => true]], 'total' => 500, 'with_point' => 480])
        : null);

    $this->getJson('/api/v1/listings/map?city=tashkent&deal=rent_long')->assertOk()
        ->assertJsonPath('data.total', 502)->assertJsonPath('data.with_point', 482)
        ->assertJsonCount(3, 'data.points');
});

it('has no native point in a sale search', function (): void {
    $response = $this->getJson('/api/v1/listings/map?city=tashkent&deal=sale')->assertOk();

    expect(array_filter(array_column($response->json('data.points'), 'number'), fn (int $number): bool => $number >= 10000000))->toBe([])
        ->and($response->json('data.total'))->toBe(24);
});
