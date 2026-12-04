<?php

use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Owner\Contracts\PlaceLookup;
use App\Services\Owner\ShownPoint;
use App\Services\Sources\Data\GeoPoint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakePlaceLookup;

/*
 * WP-84, "Drafts and the form": the server checks after the form request of WP-80 — the district belongs to the city,
 * the point lies inside the country and the city (`errors.point`), `floor ≤ floors_total`, a plausible rent once the
 * listing is not a draft (DEC-119) — `price_usd` at the reference rate (12 800 in the stub reference) and the shown
 * point of a moved point. The synthetic boundaries of `boundaries.test.geojson` stand behind `FakePlaceLookup`.
 */

beforeEach(function (): void {
    $this->user = User::factory()->create();
    Sanctum::actingAs($this->user, ['app:read', 'app:write']);
    $this->draft = OwnerListing::factory()->for($this->user)->filled()->create();
});

it('stores a point inside the city at 5 decimals with its shown point, and answers both to the owner', function (): void {
    $response = $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['lat' => 41.2851234, 'lon' => 69.2034567])->assertOk();
    $stored = $this->draft->fresh();

    $expected = ShownPoint::for($this->user->id, new GeoPoint(41.28512, 69.20346));

    expect($stored?->location)->toEqual(new GeoPoint(41.28512, 69.20346))
        ->and($stored?->shown_location?->lat)->toEqualWithDelta($expected->lat, 1e-9)
        ->and($stored?->shown_location?->lon)->toEqualWithDelta($expected->lon, 1e-9)
        ->and($response->json('data.form.lat'))->toBe(41.28512)
        ->and($response->json('data.form.lon'))->toBe(69.20346)
        ->and($response->json('data.shown_point.radius_m'))->toBe(500);
});

it('refuses a point outside the city or abroad with errors.point', function (float $lat, float $lon): void {
    $before = $this->draft->fresh()?->location;

    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['lat' => $lat, 'lon' => $lon])
        ->assertUnprocessable()->assertJsonValidationErrors(['point']);

    expect($this->draft->fresh()?->location)->toEqual($before);
})->with([
    'andijan' => [40.78, 72.35],
    'kazakhstan' => [43.24, 76.89],
]);

it('refuses a city change that leaves the stored point outside the new city', function (): void {
    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['city' => 'andijan'])
        ->assertUnprocessable()->assertJsonValidationErrors(['point']);
});

it('keeps the point when the city is cleared, and then checks a moved point against the country only', function (): void {
    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['city' => null])->assertOk()->assertJsonPath('data.form.city', null);
    expect($this->draft->fresh()?->location)->not->toBeNull();

    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['lat' => 40.78, 'lon' => 72.35])->assertOk();
    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['lat' => 43.24, 'lon' => 76.89])
        ->assertUnprocessable()->assertJsonValidationErrors(['point']);
});

it('refuses every point while no boundaries are loaded, and logs it once', function (): void {
    $this->app->instance(PlaceLookup::class, FakePlaceLookup::empty());
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message->message;
    });

    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['lat' => 41.28, 'lon' => 69.20])->assertUnprocessable()->assertJsonValidationErrors(['point']);
    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['lat' => 41.29, 'lon' => 69.21])->assertUnprocessable()->assertJsonValidationErrors(['point']);

    expect(array_filter($logged, fn (string $line): bool => str_contains($line, 'no boundaries are loaded')))->toHaveCount(1);
});

it('refuses a district of another city and drops a stale district on a city change', function (): void {
    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['district_code' => 'chirchiq'])
        ->assertUnprocessable()->assertJsonValidationErrors(['district_code']);

    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['lat' => null, 'lon' => null])->assertOk();
    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['city' => 'andijan'])->assertOk()
        ->assertJsonPath('data.form.city', 'andijan')->assertJsonPath('data.form.district_code', null);
});

it('refuses a city that is not in the reference', function (): void {
    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['city' => 'atlantis'])
        ->assertUnprocessable()->assertJsonValidationErrors(['city']);
});

it('refuses a floor above the floors of the building', function (): void {
    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['floor' => 9, 'floors_total' => 5])
        ->assertUnprocessable()->assertJsonValidationErrors(['floor']);
    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['floor' => 5, 'floors_total' => 5])->assertOk();
});

it('clears rooms for a room', function (): void {
    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['room' => true])->assertOk()
        ->assertJsonPath('data.form.room', true)->assertJsonPath('data.form.rooms', null);
});

it('computes price_usd from the reference rate', function (): void {
    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['price' => 6_400_000, 'currency' => 'UZS'])->assertOk();
    expect($this->draft->fresh()?->price_usd)->toBe(500);

    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['price' => 700, 'currency' => 'USD'])->assertOk();
    expect($this->draft->fresh()?->price_usd)->toBe(700);
});

it('lets a draft take any price but refuses an implausible rent once the listing is published (DEC-119)', function (): void {
    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['price' => 5])->assertOk();

    $active = OwnerListing::factory()->for($this->user)->filled()->active()->create();

    $this->patchJson("/api/v1/owner/listings/{$active->id}", ['price' => 5])->assertUnprocessable()->assertJsonValidationErrors(['price']);
    $this->patchJson("/api/v1/owner/listings/{$active->id}", ['price' => 450, 'currency' => 'UZS'])->assertUnprocessable()->assertJsonValidationErrors(['price']);
    $this->patchJson("/api/v1/owner/listings/{$active->id}", ['price' => 10])->assertOk();
    $this->patchJson("/api/v1/owner/listings/{$active->id}", ['price' => 9_999])->assertOk();
    $this->patchJson("/api/v1/owner/listings/{$active->id}", ['price' => 10_000])->assertUnprocessable();
    $this->patchJson("/api/v1/owner/listings/{$active->id}", ['price' => 5_000_000, 'currency' => 'UZS'])->assertOk();
});

it('keeps the shown point on a save that does not move the point, changes it on a move', function (): void {
    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['lat' => 41.28512, 'lon' => 69.20345])->assertOk();
    $shown = $this->draft->fresh()?->shown_location;

    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['rooms' => 3, 'lat' => 41.28512, 'lon' => 69.20345])->assertOk();
    expect($this->draft->fresh()?->shown_location)->toEqual($shown);

    $this->patchJson("/api/v1/owner/listings/{$this->draft->id}", ['lat' => 41.2700, 'lon' => 69.1700])->assertOk();
    expect($this->draft->fresh()?->shown_location)->not->toEqual($shown);
});

it('shows a change of an active listing in the next read without a second call (DEC-80)', function (): void {
    $active = OwnerListing::factory()->for($this->user)->filled()->active()->create();

    $this->patchJson("/api/v1/owner/listings/{$active->id}", ['rooms' => 4, 'description' => 'Обновлено'])->assertOk();

    $this->getJson("/api/v1/owner/listings/{$active->id}")->assertOk()
        ->assertJsonPath('data.form.rooms', 4)->assertJsonPath('data.form.description', 'Обновлено')
        ->assertJsonPath('data.status', 'active');
});
