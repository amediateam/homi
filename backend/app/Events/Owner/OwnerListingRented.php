<?php

namespace App\Events\Owner;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * The owner marked the listing let (WP-84 part B): WP-85 cancels its pending requests and WP-89 tells the waiting
 * seekers (BR-API-176). Carries ids, the listing number and reasons, never the owner's number.
 */
final class OwnerListingRented
{
    use Dispatchable;

    public function __construct(public readonly string $listingId, public readonly int $number) {}
}
