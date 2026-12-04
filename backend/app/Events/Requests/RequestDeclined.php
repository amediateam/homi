<?php

namespace App\Events\Requests;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * A refusal became final (WP-85, `FinalizeDecline`): the undo window of a decline ended with the request still refused
 * (`declined`, or `agent` after «Оказался риелтором»), or the owner marked a pending request a realtor's. WP-89 sends
 * the soft refusal (BR-API-181). The request id and the reason (`found`, `agent` or `null`) only.
 */
final class RequestDeclined
{
    use Dispatchable;

    public function __construct(public readonly string $requestId, public readonly ?string $reason) {}
}
