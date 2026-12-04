<?php

namespace App\Services\Owner;

use App\Enums\OwnerListingStatus;
use App\Events\Owner\OwnerListingEdited;
use App\Jobs\Owner\WritePublicPhotos;
use App\Models\OwnerListing;
use Illuminate\Support\Facades\DB;

/**
 * What a change of the photos or the description of a published owner listing sets off (WP-84, DEC-73): for an
 * `active` listing `OwnerListingEdited` after the commit; for one its owner paused the group in `paused_edits`, which the
 * resume announces; for a photo change of either, the public copies written again. A draft sets off nothing.
 */
final class OwnerListingChanges
{
    /** @param  'photos'|'description'  $group  Called inside the transaction that holds the listing's row lock. */
    public function changed(OwnerListing $listing, string $group): void
    {
        if ($listing->number === null || $listing->held_at !== null || $listing->withdrawn_at !== null) {
            return;
        }

        if ($group === 'photos' && $listing->showsPhotos()) {
            WritePublicPhotos::dispatch($listing->id);
        }

        if ($listing->status === OwnerListingStatus::Active) {
            $id = $listing->id;
            DB::afterCommit(fn () => OwnerListingEdited::dispatch($id, [$group]));

            return;
        }

        if ($listing->status === OwnerListingStatus::Paused) {
            $edits = $listing->paused_edits ?? [];

            if (! in_array($group, $edits, true)) {
                $edits[] = $group;
                sort($edits);
                $listing->forceFill(['paused_edits' => $edits])->save();
            }
        }
    }
}
