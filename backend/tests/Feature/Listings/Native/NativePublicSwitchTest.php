<?php

use App\Enums\ContactMode;
use App\Enums\ListingSort;
use App\Models\ContactRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LegacyFixtures;
use Tests\Support\NativeListings;
use Tests\Support\RequestFixtures;

/*
 * WP-86, test 14a: `owner.public` off takes every native listing out of the public answers — feed, count, new-since,
 * flow and map hold none, a native card is `404 not_found`, a request on an active native listing is
 * `409 request_closed`, the disclosure of a phone-mode one `404 contact_unavailable` — while the owner's own list is
 * unchanged; with the switch on again everything returns.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake();
    config(['legacy.media.public_url' => LegacyFixtures::MEDIA, 'legacy.rate.per_second' => 1000]);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'UTC'));
    NativeListings::onLegacy();
    $this->owner = User::factory()->telegram()->create();
    $this->seeker = RequestFixtures::seeker();
    $this->requestMode = RequestFixtures::listing(['number' => 10000601, 'published_at' => now()->subHour()], $this->owner);
    $this->phoneMode = RequestFixtures::listing(['number' => 10000602, 'contact_mode' => ContactMode::Phone, 'published_at' => now()->subHour()], $this->owner);
    NativeListings::legacyFeed([
        NativeListings::legacyItem(100301, ListingSort::New, now()->subDays(2)->getTimestamp()),
        NativeListings::legacyItem(100302, ListingSort::New, now()->subDays(3)->getTimestamp()),
    ]);
    Sanctum::actingAs($this->seeker, ['app:read', 'app:write']);
});

/** @return list<int> the numbers of a list answer */
function switchNumbers(object $test, string $path, string $key = 'data'): array
{
    return array_map(intval(...), array_column($test->getJson($path)->assertOk()->json($key), 'number'));
}

it('shows the native listings in feed, count, new-since, flow and map while the switch is on', function (): void {
    expect(switchNumbers($this, '/api/v1/listings?city=tashkent&deal=rent_long'))->toBe([10000602, 10000601, 100301, 100302]);
    $this->getJson('/api/v1/listings/count?city=tashkent&deal=rent_long')->assertOk()->assertJsonPath('data.count', 26);
    $this->getJson('/api/v1/listings/new?city=tashkent&deal=rent_long&since='.now()->subDay()->getTimestamp())->assertOk()->assertJsonPath('data.count', 14);
    $this->getJson('/api/v1/listings/flow?city=tashkent&deal=rent_long')->assertOk()->assertJsonPath('data.week', 23);

    $map = $this->getJson('/api/v1/listings/map?city=tashkent&deal=rent_long')->assertOk();

    expect($map->json('data.total'))->toBe(26)
        ->and($map->json('data.with_point'))->toBe(25)
        ->and(array_column($map->json('data.points'), 'origin'))->toContain('native');
});

it('takes every native listing out of feed, count, new-since, flow and map while the switch is off', function (): void {
    config(['owner.public' => false]);

    expect(switchNumbers($this, '/api/v1/listings?city=tashkent&deal=rent_long'))->toBe([100301, 100302]);
    $this->getJson('/api/v1/listings/count?city=tashkent&deal=rent_long')->assertOk()->assertJsonPath('data.count', 24);
    $this->getJson('/api/v1/listings/new?city=tashkent&deal=rent_long&since='.now()->subDay()->getTimestamp())->assertOk()->assertJsonPath('data.count', 12);
    $this->getJson('/api/v1/listings/flow?city=tashkent&deal=rent_long')->assertOk()->assertJsonPath('data.week', 21);

    $map = $this->getJson('/api/v1/listings/map?city=tashkent&deal=rent_long')->assertOk();

    expect($map->json('data.total'))->toBe(24)
        ->and($map->json('data.with_point'))->toBe(23)
        ->and(array_filter(array_column($map->json('data.points'), 'number'), fn (int $number): bool => $number >= 10000000))->toBe([]);
});

it('answers a native card with 404 not_found while the switch is off, and the card again once it is on', function (): void {
    $this->getJson('/api/v1/listings/10000601')->assertOk()->assertJsonPath('data.number', 10000601);

    config(['owner.public' => false]);
    $this->getJson('/api/v1/listings/10000601')->assertNotFound()->assertJsonPath('code', 'not_found');
    $this->getJson('/api/v1/listings/10000602')->assertNotFound()->assertJsonPath('code', 'not_found');

    config(['owner.public' => true]);
    $this->getJson('/api/v1/listings/10000601')->assertOk()->assertJsonPath('data.number', 10000601);
});

it('answers a request on an active native listing with 409 request_closed while the switch is off, and creates it once it is on', function (): void {
    config(['owner.public' => false]);

    $this->postJson('/api/v1/listings/10000601/contact-request', RequestFixtures::body($this->seeker))->assertStatus(409)->assertJsonPath('code', 'request_closed');

    config(['owner.public' => true]);
    $this->postJson('/api/v1/listings/10000601/contact-request', RequestFixtures::body($this->seeker))->assertCreated()->assertJsonPath('data.status', 'pending');
});

it('answers the disclosure of a phone-mode native listing with 404 contact_unavailable while the switch is off, and gives the number once it is on', function (): void {
    config(['owner.public' => false]);

    $this->postJson('/api/v1/listings/10000602/contact')->assertNotFound()->assertJsonPath('code', 'contact_unavailable');

    config(['owner.public' => true]);
    $this->postJson('/api/v1/listings/10000602/contact')->assertOk()->assertJsonPath('data.phone', '+998901234567');
});

it('keeps the owner\'s own list unchanged while the switch is off', function (): void {
    Sanctum::actingAs($this->owner, ['app:read', 'app:write']);
    $ids = fn (): array => array_column($this->getJson('/api/v1/owner/listings')->assertOk()->json('data.items'), 'id');
    $expected = [$this->requestMode->id, $this->phoneMode->id];

    expect($ids())->toEqualCanonicalizing($expected);

    config(['owner.public' => false]);
    expect($ids())->toEqualCanonicalizing($expected);

    config(['owner.public' => true]);
    expect($ids())->toEqualCanonicalizing($expected);
});

it('keeps the owner\'s answer to a pending request working while the switch is off', function (): void {
    $pending = ContactRequest::factory()->on($this->requestMode)->create();
    config(['owner.public' => false]);

    Sanctum::actingAs($this->owner, ['app:read', 'app:write']);
    $this->postJson("/api/v1/owner/requests/{$pending->id}/answer", ['action' => 'give'])->assertOk()->assertJsonPath('data.status', 'given');
});
