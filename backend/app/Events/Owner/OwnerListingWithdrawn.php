<?php

namespace App\Events\Owner;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * The listing left the feed (WP-84 part B): `paused` by its owner, `removed` by its owner, `held` by an operator or
 * the votes, `withdrawn` by an operator. WP-57 turns every reason but `paused` into «Объявление снято» on sent cards.
 * Carries ids, the listing number and reasons, never the owner's number.
 */
final class OwnerListingWithdrawn
{
    use Dispatchable;

    /**
     * @param  'paused'|'removed'|'held'|'withdrawn'  $reason
     */
    public function __construct(public readonly string $listingId, public readonly int $number, public readonly string $reason) {}
}
