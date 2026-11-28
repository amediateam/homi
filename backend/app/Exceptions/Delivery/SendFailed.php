<?php

namespace App\Exceptions\Delivery;

use RuntimeException;
use Throwable;

/**
 * A radar send failed (WP-46, thrown by the sender of WP-57): `permanent` for a failure no retry mends (the user
 * blocked the bot, the chat is gone), else transient (a timeout, a server error). `reason` is a short code kept in
 * `radar_outbox.fail_reason`; it carries no personal data.
 */
class SendFailed extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly bool $permanent, ?Throwable $previous = null)
    {
        parent::__construct("A radar send failed: {$reason}.", previous: $previous);
    }
}
