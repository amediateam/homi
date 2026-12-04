<?php

namespace App\Services\Requests;

use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Listings\Contracts\OwnerOverlayData;
use App\Services\Listings\ListingNumber;

/**
 * The owner cabinet's per-user part of a card from HOMI's tables (WP-85, replacing WP-42's `NullOwnerOverlayData`):
 * `ownListings()` the caller's own owner listings among the native numbers (`owner.mine`, `owner.listing_id`), and
 * `contactRequests()` his latest request per number (`RequestStates`, every number). Both are read per call and never
 * cached with the card.
 */
final readonly class NativeOwnerOverlayData implements OwnerOverlayData
{
    public function __construct(private RequestStates $states) {}

    public function ownListings(User $user, array $numbers): array
    {
        $native = array_values(array_filter($numbers, ListingNumber::isNative(...)));

        if ($native === []) {
            return [];
        }

        /** @var array<int, string> $own */
        $own = OwnerListing::query()->whereBelongsTo($user)->whereIn('number', $native)->pluck('id', 'number')->all();

        return $own;
    }

    public function contactRequests(User $user, array $numbers): array
    {
        return $this->states->forUser($user, $numbers);
    }
}
