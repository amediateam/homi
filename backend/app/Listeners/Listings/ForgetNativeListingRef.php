<?php

namespace App\Listeners\Listings;

use App\Events\Owner\OwnerListingErased;
use App\Services\Listings\ListingNumber;
use App\Services\Listings\ListingRefs;

/**
 * Retires the `listing_refs` row of a native listing that was erased with its owner or purged (WP-86): the phone author
 * key goes from that row, and `gone_at` is set, so the overlay, the block answers, the personal writes and the radar
 * deliveries treat the number as gone. The number and its district stay, as for a legacy listing that is gone. Other
 * copies of the key are not this listener's: a user's block keeps the key it blocked (WP-44), and WP-84's votes keep
 * theirs.
 *
 * Synchronous: the event is dispatched after the erasure's commit, and the update is one indexed write. The purge also
 * retires the row in its own transaction (`OwnerRetention`), so a replayed purge, which raises no event, retires it
 * too. A late `RememberNativeListingRef` of the same number reads the listing under its lock and finds none (erased) or
 * a purged one, and writes nothing.
 */
final readonly class ForgetNativeListingRef
{
    public function __construct(private ListingRefs $refs) {}

    public function handle(OwnerListingErased $event): void
    {
        if (ListingNumber::isNative($event->number)) {
            $this->refs->forgetNative($event->number);
        }
    }
}
