<?php

namespace Database\Factories;

use App\Enums\ContactRequestStatus;
use App\Enums\RequestWho;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A pending request of a new seeker on a new active owner listing, expiring in 48 hours; `for()` puts it on a given
 * listing, with that listing's number and owner.
 *
 * @extends Factory<ContactRequest>
 */
class ContactRequestFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'owner_listing_id' => OwnerListing::factory()->active(),
            'listing_number' => fn (array $attributes): int => (int) OwnerListing::query()->whereKey($attributes['owner_listing_id'])->value('number'),
            'owner_id' => fn (array $attributes): int => (int) OwnerListing::query()->whereKey($attributes['owner_listing_id'])->value('user_id'),
            'seeker_id' => User::factory(),
            'who' => RequestWho::Couple,
            'people' => 2,
            'move_in' => 'next week',
            'message' => 'We would like to see the flat.',
            'seeker_first_name' => 'Dilnoza',
            'status' => ContactRequestStatus::Pending,
            'expires_at' => now()->addHours(48),
            'consent_version' => (string) config('owner.consent_version'),
        ];
    }

    /** On the given listing, with its number and owner. */
    public function on(OwnerListing $listing): static
    {
        return $this->state(fn (): array => [
            'owner_listing_id' => $listing->id,
            'listing_number' => (int) $listing->number,
            'owner_id' => $listing->user_id,
        ]);
    }

    /** In the given status (`answered_at` set for an answered one, `closed_at` for a closed one). */
    public function status(ContactRequestStatus $status): static
    {
        return $this->state(fn (): array => [
            'status' => $status,
            'answered_at' => in_array($status, [ContactRequestStatus::Given, ContactRequestStatus::Declined, ContactRequestStatus::Agent], true) ? now() : null,
            'closed_at' => in_array($status, [ContactRequestStatus::Expired, ContactRequestStatus::Cancelled], true) ? now() : null,
        ]);
    }
}
