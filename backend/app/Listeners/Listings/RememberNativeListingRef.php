<?php

namespace App\Listeners\Listings;

use App\Events\Owner\OwnerListingPublished;
use App\Models\OwnerListing;
use App\Services\Listings\AuthorKey;
use App\Services\Listings\ListingNumber;
use App\Services\Listings\ListingRefs;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;

/**
 * Files a published native listing in `listing_refs` (WP-86, "Author key and listing references"): no channel and no
 * post, the owner listing's `phone_author_key` of WP-84 as a `phone` author, and its district. So the overlay's
 * blocked-author step and WP-44's blocks, votes and personal lists work for a native number as for a legacy one, and a
 * block of the owner also hides the legacy listings filed under the same number's key.
 *
 * Queue `default`; an upsert by number, so a repeated or a late run changes nothing more. The listing is read under
 * its row lock, the lock the erasure and the purge take, and filed in the same transaction: a run that overlaps an
 * erasure or a purge either files before it (and `ForgetNativeListingRef` or the purge retires the row after) or finds
 * the listing gone or purged and files nothing. One without a phone author key files only its number and district
 * (its author cannot be blocked).
 */
final class RememberNativeListingRef implements ShouldQueue
{
    public string $queue = 'default';

    public function __construct(private readonly ListingRefs $refs) {}

    public function handle(OwnerListingPublished $event): void
    {
        if (! ListingNumber::isNative($event->number)) {
            return;
        }

        DB::transaction(function () use ($event): void {
            $listing = OwnerListing::query()->where('id', $event->listingId)->where('number', $event->number)
                ->whereNull('purged_at')->lockForUpdate()->first(['id', 'number', 'district_code', 'phone_author_key']);

            if ($listing === null) {
                return;
            }

            $key = $listing->phone_author_key;
            $this->refs->rememberNative($event->number, $key === null ? null : new AuthorKey($key, 'phone'), $listing->district_code);
        });
    }
}
