<?php

namespace App\Events\Requests;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A pending request was not answered in time (WP-85, `requests:expire`): WP-89 tells the seeker. The request id only.
 */
final class RequestExpired
{
    use Dispatchable;

    public function __construct(public readonly string $requestId) {}
}
