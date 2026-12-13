<?php

namespace App\Services\Privacy\Erasers;

use App\Enums\RedactionCause;
use App\Events\Owner\OwnerListingErased;
use App\Events\Owner\OwnerListingWithdrawn;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Notices\OwnerNoticeRedactor;
use App\Services\Owner\OwnerPhotoService;
use App\Services\Owner\OwnerRetention;
use App\Services\Privacy\Contracts\CustomEraser;
use Illuminate\Support\Facades\DB;

/**
 * The owner listings of an erased user (WP-84): every listing and its photo references inside the erasure's
 * transaction; after the commit, the originals no other reference names and the public copies (`OwnerPhotoService::
 * forget()`). The owners' notices of requests still on a listing are redacted first (`OwnerNoticeRedactor`, P17; in
 * practice `ContactRequestEraser` has deleted them already). Their opens and check results go with them (foreign
 * keys, cascade). After the commit a listing that was
 * in the feed raises `OwnerListingWithdrawn` (`removed`) and every numbered one `OwnerListingErased` (`erased`).
 * ErasureService writes the takedown marks when it first locks the listings, before any request locks. No
 * ledger entry of its own: the erasure's `user` entry removes the listings again on a replay.
 */
final class OwnerListingEraser implements CustomEraser
{
    public function __construct(private readonly OwnerPhotoService $photos, private readonly OwnerNoticeRedactor $redactor) {}

    public function erase(User $user): int
    {
        $events = [];

        foreach (OwnerListing::query()->whereBelongsTo($user)->orderBy('id')->lockForUpdate()->get() as $listing) {
            $this->photos->forget($listing);
            $this->redactor->forRequests(OwnerRetention::requestIds($listing->id), RedactionCause::Erased);

            if ($listing->number !== null) {
                $events[] = [$listing->id, $listing->number, $listing->listed()];
            }
        }

        $deleted = OwnerListing::query()->whereBelongsTo($user)->delete();

        DB::afterCommit(function () use ($events): void {
            foreach ($events as [$id, $number, $listed]) {
                if ($listed) {
                    OwnerListingWithdrawn::dispatch($id, $number, 'removed');
                }

                OwnerListingErased::dispatch($id, $number, 'erased');
            }
        });

        return $deleted;
    }
}
