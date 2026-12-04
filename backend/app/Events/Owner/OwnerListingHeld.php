<?php

namespace App\Events\Owner;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * An automatic hold of the listing (WP-84 part B): `check_agent` at publish, `votes_agent`, `votes_fraud` or
 * `votes_rented` by the votes. WP-89 tells the operators, who decide; nothing releases it by time (DEC-83). Carries
 * ids, the listing number and reasons, never the owner's number.
 */
final class OwnerListingHeld
{
    use Dispatchable;

    /**
     * @param  string  $reason  an `OwnerHoldReason` value
     */
    public function __construct(public readonly string $listingId, public readonly int $number, public readonly string $reason) {}
}
