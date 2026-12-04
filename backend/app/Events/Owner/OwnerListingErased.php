<?php

namespace App\Events\Owner;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A listing with a number was erased with its owner or purged (WP-84 part B): WP-89 edits the operators' sent notices
 * of it. Carries ids, the listing number and reasons, never the owner's number.
 */
final class OwnerListingErased
{
    use Dispatchable;

    /**
     * @param  'erased'|'purged'  $reason
     */
    public function __construct(public readonly string $listingId, public readonly int $number, public readonly string $reason) {}
}
