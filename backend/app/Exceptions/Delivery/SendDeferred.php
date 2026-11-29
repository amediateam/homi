<?php

namespace App\Exceptions\Delivery;

use Throwable;

/**
 * Not now, and no message left (WP-46, thrown by the sender of WP-57): a send limit or a `retry_after` of Telegram's
 * `429`. The delivery job defers the item (every item of a digest) by `retryIn` seconds without counting an attempt,
 * stops for this user and runs again after the delay, so pacing never uses up attempts.
 */
final class SendDeferred extends SendFailed
{
    public function __construct(public readonly int $retryIn, string $reason = 'deferred', ?Throwable $previous = null)
    {
        parent::__construct($reason, false, $previous);
    }
}
