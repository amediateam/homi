<?php

use App\Enums\ChannelPhotoStatus;
use App\Enums\PropertyType;
use App\Models\ChannelListing;
use App\Models\ChannelListingPhoto;
use App\Models\HarvestedMedian;
use App\Models\ListingMark;
use App\Services\Sources\Data\GeoPoint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\ContractSamples;
use Tests\Support\NativeListings;

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->travelTo('2026-12-27 12:00:00');
    config([
        'owner.public' => true, 'sources.allow_stub' => false, 'sources.native_stubs' => false,
        'brand.bot_username' => 'homi_fixture_bot', 'media.public_url' => 'https://cdn.homi.test',
    ]);
    $this->artisan('reference:load')->assertSuccessful();
    NativeListings::onNative();
    ContractSamples::useDriver(['source.reference', 'source.landing.live', 'source.landing.pins'], 'native');
});

it('counts the flats of the channels and of the owners together', function (): void {
    NativeListings::publish(['number' => 10002001, 'published_at' => now()->subMinutes(30), 'district_code' => 'mirobod', 'rooms' => 2]);
    ChannelListing::factory()->create(['number' => 1000001, 'posted_at' => now()->subMinutes(10)]);
    ChannelListing::factory()->create(['number' => 1000002, 'posted_at' => now()->subDays(2), 'rooms' => 3]);
    ChannelListing::factory()->create(['number' => 1000003, 'posted_at' => now()->subDays(8), 'district_code' => null]);
    ChannelListing::factory()->sale()->count(2)->create(['district_code' => 'mirobod']);

    $live = $this->getJson('/api/v1/landing/live')->assertOk()->assertJsonPath('meta.source', 'native')
        ->assertJsonPath('data.day', 2)->assertJsonPath('data.week', 3)
        ->assertJsonPath('data.sheet.all', ['count' => 4, 'per_day' => 3 / 7])
        ->assertJsonPath('data.sheet.demo', ['count' => 2, 'per_day' => 2 / 7])
        ->assertJsonPath('data.showcase.rent', [['district_code' => 'chilonzor', 'count' => 2], ['district_code' => 'mirobod', 'count' => 1]])
        ->assertJsonPath('data.showcase.sale', [['district_code' => 'mirobod', 'count' => 2]])
        ->assertJsonPath('data.latest.0.seen_at', now()->subMinutes(10)->toIso8601String())
        ->assertJsonPath('data.latest.0.link', 'https://t.me/homi_fixture_bot?startapp=l_1000001-web');
    expect(array_column($live->json('data.latest'), 'number'))->toBe([1000001, 10002001, 1000002, 1000003]);
});

it('leaves out what the site does not show', function (): void {
    ChannelListing::factory()->create(['city' => 'andijan', 'district_code' => null]);
    ChannelListing::factory()->create(['type' => PropertyType::Room, 'rooms' => 1]);
    ChannelListing::factory()->create(['price_usd' => null]);
    ChannelListing::factory()->create(['rooms' => null]);
    ChannelListing::factory()->rentDaily()->create();
    ChannelListing::factory()->withdrawn()->create();
    $marked = ChannelListing::factory()->create();
    ListingMark::factory()->create(['listing_number' => $marked->number, 'rented_at' => null, 'taken_down_at' => now()]);
    ChannelListing::factory()->withdrawn()->create(['merged_into_id' => $marked->id]);

    $this->getJson('/api/v1/landing/live')->assertOk()->assertJsonPath('data.latest', [])
        ->assertJsonPath('data.day', 0)->assertJsonPath('data.sheet.all.count', 0)->assertJsonPath('data.showcase', ['rent' => [], 'sale' => []]);
    $this->getJson('/api/v1/landing/pins')->assertOk()->assertJsonPath('data.pins', []);
});

it('puts the newest flats inside the image on the map, for rent and for sale', function (): void {
    HarvestedMedian::factory()->create(['value_usd' => 500]);
    NativeListings::publish(['number' => 10002001, 'published_at' => now()->subMinutes(20), 'shown_location' => new GeoPoint(41.3, 69.25), 'price_usd' => 300]);
    $flat = ChannelListing::factory()->create([
        'number' => 1000001, 'posted_at' => now()->subMinutes(5), 'location' => new GeoPoint(41.3111, 69.2797), 'price' => 400, 'price_usd' => 400, 'author_role' => 'agent',
    ]);
    ChannelListingPhoto::factory()->for($flat, 'listing')->create(['status' => ChannelPhotoStatus::Ready, 'path' => 'channels/ab/fixture.jpg']);
    ChannelListing::factory()->create(['number' => 1000002, 'posted_at' => now()->subDays(8), 'price_usd' => 200]);
    ChannelListing::factory()->create(['number' => 1000003, 'location' => new GeoPoint(41.5, 69.25), 'price_usd' => 401]);
    ChannelListing::factory()->create(['number' => 1000004, 'location' => null, 'price_usd' => 350]);
    ChannelListing::factory()->sale()->create(['number' => 1000005, 'author_role' => 'owner']);

    $rent = $this->getJson('/api/v1/landing/pins')->assertOk()->assertJsonPath('data.bargains_week', 3)
        ->assertJsonPath('data.pins.0.x', 58.74)->assertJsonPath('data.pins.0.y', 43.09)
        ->assertJsonPath('data.pins.0.delta_pct', -20)->assertJsonPath('data.pins.0.tone', 'good')
        ->assertJsonPath('data.pins.0.is_owner', false)->assertJsonPath('data.pins.1.is_owner', true)->assertJsonPath('data.pins.2.is_owner', null)
        ->assertJsonPath('data.pins.0.age_min', 5)->assertJsonPath('data.pins.0.in_all', true)
        ->assertJsonPath('data.medians.0.median_usd', 500);
    expect(array_column($rent->json('data.pins'), 'number'))->toBe([1000001, 10002001, 1000002]);
    expect($rent->json('data.pins.0.photo_url'))->toEndWith('channels/ab/fixture.jpg?v=1');

    $this->getJson('/api/v1/landing/pins?deal=sale')->assertOk()->assertJsonCount(1, 'data.pins')
        ->assertJsonPath('data.pins.0.number', 1000005)->assertJsonPath('data.pins.0.price_usd', 60000)->assertJsonPath('data.pins.0.is_owner', true)
        ->assertJsonPath('data.medians', [])->assertJsonPath('data.bargains_week', null);
});

it('keeps the channels on the site while the owners are switched off', function (): void {
    HarvestedMedian::factory()->create();
    NativeListings::publish(['number' => 10002001]);
    ChannelListing::factory()->create(['number' => 1000001]);
    $this->getJson('/api/v1/landing/live')->assertOk()->assertJsonCount(2, 'data.latest');

    config(['owner.public' => false]);

    $this->getJson('/api/v1/landing/live')->assertOk()->assertJsonCount(1, 'data.latest')->assertJsonPath('data.latest.0.number', 1000001);
    $this->getJson('/api/v1/landing/pins')->assertOk()->assertJsonCount(1, 'data.pins')->assertJsonCount(1, 'data.medians');
});

it('never shows a phone, a text, the channel or a landmark with a contact', function (string $landmark): void {
    $flat = ChannelListing::factory()->create([
        'number' => 1000001, 'landmark' => $landmark, 'text' => 'Private text, +998 00 123-45-67',
        'location' => new GeoPoint(41.2934567, 69.2456789), 'contact_username' => 'fixture_author',
    ]);
    $flat->channel->update(['username' => 'fixture_channel', 'title' => 'Private channel']);

    $body = '';
    foreach (['live', 'pins', 'pins?deal=sale'] as $path) {
        $body .= $this->getJson("/api/v1/landing/{$path}")->assertOk()->getContent();
    }

    expect($body)->toContain('l_1000001-web');
    expect(preg_replace('/\D/', '', $body))->not->toContain('001234567');
    foreach (['Private', 'fixture_author', 'fixture_channel', '41.2934', '69.2456', '** *** **', $landmark] as $private) {
        expect($body)->not->toContain($private);
    }
})->with(['Near +998 00 123 45 67', 'Near @fixture_agent', 'Metro 00•123•45•67']);

it('reads the same few rows however many flats a channel has', function (string $path): void {
    ChannelListing::factory()->count(3)->create();
    $queries = function () use ($path): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson("/api/v1/landing/{$path}")->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $few = $queries();
    ChannelListing::factory()->count(20)->create();
    $this->travel(61)->seconds();

    expect($queries())->toBeLessThanOrEqual($few);
})->with(['live', 'pins']);
