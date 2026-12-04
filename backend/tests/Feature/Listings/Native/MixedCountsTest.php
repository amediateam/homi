<?php

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LegacyFixtures;
use Tests\Support\NativeListings;

/*
 * WP-86, test 8: count, the new-since count and the flow's week are legacy's (the golden fixtures: 24, 12 and 21) plus
 * the matching native listings; `days` and `options` stay legacy's.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake();
    config(['legacy.media.public_url' => LegacyFixtures::MEDIA, 'legacy.rate.per_second' => 1000]);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'UTC'));
    NativeListings::onLegacy();
    Sanctum::actingAs(User::factory()->create(), ['app:read']);
});

/** Three matching native listings published 1 hour, 3 days and 10 days ago, and one of another city. */
function mixedCountRows(): void
{
    NativeListings::publish(['number' => 10000401, 'published_at' => now()->subHour()]);
    NativeListings::publish(['number' => 10000402, 'published_at' => now()->subDays(3)]);
    NativeListings::publish(['number' => 10000403, 'published_at' => now()->subDays(10)]);
    NativeListings::publish(['number' => 10000404, 'city' => 'samarkand', 'published_at' => now()->subHour()]);
}

it('adds the matching native listings to the count', function (): void {
    mixedCountRows();

    $this->getJson('/api/v1/listings/count?city=tashkent&deal=rent_long')->assertOk()
        ->assertJsonPath('data.count', 27)->assertJsonPath('meta.source', 'legacy');
    $this->getJson('/api/v1/listings/count?city=tashkent&deal=sale')->assertOk()->assertJsonPath('data.count', 24);
    $this->getJson('/api/v1/listings/count?city=tashkent&deal=rent_long&rooms_min=3')->assertOk()->assertJsonPath('data.count', 24);
});

it('adds the native listings published after since to the new-since count, and not one published before', function (): void {
    mixedCountRows();
    $since = now()->subDays(2)->getTimestamp();

    $this->getJson("/api/v1/listings/new?city=tashkent&deal=rent_long&since={$since}")->assertOk()->assertJsonPath('data.count', 13);
    $this->getJson('/api/v1/listings/new?city=tashkent&deal=rent_long&since='.now()->getTimestamp())->assertOk()->assertJsonPath('data.count', 12);
});

it('adds the native listings of the last seven days to the flow\'s week and keeps days and options', function (): void {
    mixedCountRows();

    $response = $this->getJson('/api/v1/listings/flow?city=tashkent&deal=rent_long')->assertOk();

    $response->assertJsonPath('data.week', 23)->assertJsonPath('data.days', 7)->assertJsonPath('data.options', []);
});

it('counts a native listing published exactly at since as not new, and one a second later as new', function (): void {
    $since = now()->subHour();
    NativeListings::publish(['number' => 10000405, 'published_at' => $since]);

    $this->getJson("/api/v1/listings/new?city=tashkent&deal=rent_long&since={$since->getTimestamp()}")->assertOk()->assertJsonPath('data.count', 12);
    $this->getJson('/api/v1/listings/new?city=tashkent&deal=rent_long&since='.($since->getTimestamp() - 1))->assertOk()->assertJsonPath('data.count', 13);
});

it('counts a native listing published exactly seven days ago in the week, and one a second earlier not', function (): void {
    NativeListings::publish(['number' => 10000406, 'published_at' => now()->subDays(7)]);
    NativeListings::publish(['number' => 10000407, 'published_at' => now()->subDays(7)->subSecond()]);

    $this->getJson('/api/v1/listings/flow?city=tashkent&deal=rent_long')->assertOk()->assertJsonPath('data.week', 22);
});

it('keeps the counts legacy\'s alone without native rows', function (): void {
    $this->getJson('/api/v1/listings/count?city=tashkent&deal=rent_long')->assertJsonPath('data.count', 24);
    $this->getJson('/api/v1/listings/flow?city=tashkent&deal=rent_long')->assertJsonPath('data.week', 21);
});
