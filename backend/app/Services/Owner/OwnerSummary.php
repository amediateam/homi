<?php

namespace App\Services\Owner;

use App\Models\OwnerListing;
use App\Models\OwnerWaitlistEntry;
use App\Models\User;

/**
 * The owner cabinet's signals of `GET /me` and a sign-in (WP-80 `owner`, WP-84 part B): `has_listings` whether the
 * caller has any owner listing, drafts included; `waitlisted` whether `PUT /owner/waitlist` was called. `pending` is
 * WP-85's.
 */
final class OwnerSummary
{
    /** @return array{has_listings: bool, waitlisted: bool} */
    public function for(User $user): array
    {
        return [
            'has_listings' => OwnerListing::query()->whereBelongsTo($user)->exists(),
            'waitlisted' => OwnerWaitlistEntry::query()->whereKey($user->getKey())->exists(),
        ];
    }

    /** Puts the caller on the waitlist of the cabinet's opening (BR-API-182); a second call changes nothing. */
    public function waitlist(User $user): void
    {
        OwnerWaitlistEntry::query()->insertOrIgnore(['user_id' => $user->getKey(), 'created_at' => now()]);
    }
}
