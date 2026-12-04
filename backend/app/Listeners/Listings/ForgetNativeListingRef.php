<?php

namespace App\Listeners\Listings;

use App\Events\Owner\OwnerListingErased;
use App\Services\Listings\ListingNumber;
use App\Services\Listings\ListingRefs;

/**
 * Retires the `listing_refs` row of a native listing that was erased with its owner or purged (WP-86): the phone author
 * key goes, so no copy of it outlives WP-84's erasure and retention, and `gone_at` is set, so the overlay, the block
 * answers, the personal writes and the radar deliveries treat the number as gone. The number and its district stay,
 * as for a legacy listing that is gone.
 *
 * Synchronous: the event is dispatched after the erasure's commit, and the update is one indexed write. A late
 * `RememberNativeListingRef` of the same number finds no listing to file (erased) or a purged one, and writes nothing.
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
