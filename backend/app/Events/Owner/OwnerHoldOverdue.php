<?php

namespace App\Events\Owner;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * An automatic hold has waited `owner.holds.remind_after_hours` without an operator's decision (WP-84 part B, DEC-83):
 * WP-89 reminds the operators once per hold. Carries ids, the listing number and reasons, never the owner's number.
 */
final class OwnerHoldOverdue
{
    use Dispatchable;

    /**
     * @param  string  $heldAt  ISO 8601
     */
    public function __construct(public readonly string $listingId, public readonly int $number, public readonly string $holdReason, public readonly string $heldAt) {}
}
