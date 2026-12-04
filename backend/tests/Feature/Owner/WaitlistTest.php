<?php

use App\Models\OwnerListing;
use App\Models\OwnerWaitlistEntry;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

/*
 * WP-84 part B, "Waitlist and `GET /me`": `PUT /owner/waitlist` is idempotent, and `GET /me`'s `owner` says whether
 * the caller has any listing (drafts included) and is on the waitlist.
 */

beforeEach(function (): void {
    $this->user = User::factory()->create();
    Sanctum::actingAs($this->user, ['app:read', 'app:write']);
});

it('puts the caller on the waitlist once, however often it is called, while the cabinet is off', function (): void {
    config(['owner.enabled' => false]);

    $this->putJson('/api/v1/owner/waitlist')->assertNoContent();
    $this->putJson('/api/v1/owner/waitlist')->assertNoContent();

    expect(OwnerWaitlistEntry::query()->sole()->user_id)->toBe($this->user->id);
});

it('answers the owner signals in GET /me', function (): void {
    $this->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.owner', ['pending' => 0, 'has_listings' => false, 'waitlisted' => false]);

    OwnerListing::factory()->for($this->user)->create();
    $this->putJson('/api/v1/owner/waitlist')->assertNoContent();
    OwnerListing::factory()->for(User::factory())->active()->create();

    $this->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.owner', ['pending' => 0, 'has_listings' => true, 'waitlisted' => true]);
});
