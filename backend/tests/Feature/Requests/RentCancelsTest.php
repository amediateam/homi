<?php

use App\Enums\ContactRequestStatus;
use App\Events\Owner\OwnerListingRented;
use App\Events\Requests\RequestsCancelledByRent;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Support\RequestFixtures;

/*
 * WP-85, "Expiry and the let flat" (BR-API-176): «Сдано» cancels the pending requests of the listing, leaves the given
 * ones, and dispatches one `RequestsCancelledByRent` with the listing id and the cancelled ids.
 */

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 07:00:00', 'UTC'));
    Queue::fake();
    Event::fake([RequestsCancelledByRent::class]);
    $this->owner = User::factory()->create();
    $this->listing = RequestFixtures::listing(['number' => 10000001], $this->owner);
    $this->pending = ContactRequest::factory()->on($this->listing)->count(2)->create();
    $this->given = ContactRequest::factory()->on($this->listing)->status(ContactRequestStatus::Given)->create();
});

it('cancels the two pending requests on «rented», leaves the given one and dispatches one RequestsCancelledByRent', function (): void {
    Sanctum::actingAs($this->owner, ['app:read', 'app:write']);

    $this->putJson("/api/v1/owner/listings/{$this->listing->id}/status", ['status' => 'rented'])->assertOk()->assertJsonPath('data.status', 'rented');

    foreach ($this->pending as $request) {
        $row = $request->fresh() ?? throw new LogicException;
        expect($row->status)->toBe(ContactRequestStatus::Cancelled)->and($row->closed_at?->getTimestamp())->toBe(now()->getTimestamp());
    }

    expect($this->given->fresh()?->status)->toBe(ContactRequestStatus::Given)->and($this->given->fresh()?->closed_at)->toBeNull();
    Event::assertDispatchedTimes(RequestsCancelledByRent::class, 1);
    Event::assertDispatched(RequestsCancelledByRent::class, fn (RequestsCancelledByRent $event): bool => $event->listingId === $this->listing->id
        && collect($event->requestIds)->sort()->values()->all() === $this->pending->pluck('id')->sort()->values()->all());
});

it('does the same for the OwnerListingRented event itself, and leaves the requests of another listing', function (): void {
    $elsewhere = ContactRequest::factory()->on(RequestFixtures::listing(['number' => 10000002]))->create();

    OwnerListingRented::dispatch($this->listing->id, 10000001);

    expect(ContactRequest::query()->where('status', 'cancelled')->count())->toBe(2)
        ->and($elsewhere->fresh()?->status)->toBe(ContactRequestStatus::Pending);
    Event::assertDispatchedTimes(RequestsCancelledByRent::class, 1);
});

it('dispatches nothing for a listing without pending requests, and nothing twice', function (): void {
    OwnerListingRented::dispatch($this->listing->id, 10000001);
    OwnerListingRented::dispatch($this->listing->id, 10000001);
    OwnerListingRented::dispatch(OwnerListing::factory()->active()->create()->id, 10000009);

    Event::assertDispatchedTimes(RequestsCancelledByRent::class, 1);
});

it('does not cancel on a pause or a removal, and tells the seeker on his card that the request is cancelled', function (): void {
    Sanctum::actingAs($this->owner, ['app:read', 'app:write']);
    $this->putJson("/api/v1/owner/listings/{$this->listing->id}/status", ['status' => 'paused'])->assertOk();
    expect(ContactRequest::query()->where('status', 'pending')->count())->toBe(2);

    $this->putJson("/api/v1/owner/listings/{$this->listing->id}/status", ['status' => 'active'])->assertOk();
    $this->putJson("/api/v1/owner/listings/{$this->listing->id}/status", ['status' => 'rented'])->assertOk();

    $seeker = User::query()->findOrFail($this->pending[0]->seeker_id);
    Sanctum::actingAs($seeker, ['app:read', 'app:write']);
    $this->getJson('/api/v1/listings/10000001')->assertOk()->assertJsonPath('data.contact.request.status', 'cancelled');
});

it('lets the seeker send no new request on the let flat: 409 request_closed', function (): void {
    Sanctum::actingAs($this->owner, ['app:read', 'app:write']);
    $this->putJson("/api/v1/owner/listings/{$this->listing->id}/status", ['status' => 'rented'])->assertOk();
    $seeker = RequestFixtures::seeker();
    Sanctum::actingAs($seeker, ['app:read', 'app:write']);

    $this->postJson('/api/v1/listings/10000001/contact-request', RequestFixtures::body($seeker))->assertStatus(409)->assertJsonPath('code', 'request_closed');
});
