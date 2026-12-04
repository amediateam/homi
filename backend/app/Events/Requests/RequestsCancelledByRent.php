<?php

namespace App\Events\Requests;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * The owner marked his listing let and its pending requests were cancelled (WP-85, BR-API-176): WP-89 tells the
 * waiting seekers. `listingId` is the owner listing, `null` for the relayed requests of WP-87; ids only.
 */
final class RequestsCancelledByRent
{
    use Dispatchable;

    /** @param  list<string>  $requestIds */
    public function __construct(public readonly ?string $listingId, public readonly array $requestIds) {}
}
