<?php

namespace App\Services\Privacy\Erasers;

use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Owner\OwnerPhotoService;
use App\Services\Privacy\Contracts\CustomEraser;

/**
 * The owner listings of an erased user (WP-84): every listing and its photo references inside the erasure's
 * transaction; after the commit, the originals no other reference names and the public copies (`OwnerPhotoService::
 * forget()`). Their opens go with them (foreign key, cascade). Part B of WP-84 adds `OwnerListingErased` and the
 * ledger's entry per listing.
 */
final class OwnerListingEraser implements CustomEraser
{
    public function __construct(private readonly OwnerPhotoService $photos) {}

    public function erase(User $user): int
    {
        foreach (OwnerListing::query()->whereBelongsTo($user)->lockForUpdate()->get() as $listing) {
            $this->photos->forget($listing);
        }

        return OwnerListing::query()->whereBelongsTo($user)->delete();
    }
}
