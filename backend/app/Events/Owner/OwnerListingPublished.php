<?php

namespace App\Events\Owner;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * The listing entered the feed or returned to it (WP-84 part B): `first` at its first publish (or the release of a
 * hold of its first publish), `released` after an operator's release or restore, `resumed` when its owner resumed it, with
 * `fields` the groups changed while it was paused. WP-89 tells the operators; WP-46's next poll finds it. Carries ids,
 * the listing number and reasons, never the owner's number.
 */
final class OwnerListingPublished
{
    use Dispatchable;

    /**
     * @param  'first'|'released'|'resumed'  $reason
     * @param  list<string>  $fields
     */
    public function __construct(public readonly string $listingId, public readonly int $number, public readonly string $reason, public readonly array $fields = []) {}
}
