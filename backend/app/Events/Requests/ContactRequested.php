<?php

namespace App\Events\Requests;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A seeker sent a contact request on a native owner listing (WP-85): WP-89 tells the owner in the bot. Dispatched after
 * commit; it carries the request id only — never the seeker's name, his message or a number.
 */
final class ContactRequested
{
    use Dispatchable;

    public function __construct(public readonly string $requestId) {}
}
