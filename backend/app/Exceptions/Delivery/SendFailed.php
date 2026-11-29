<?php

namespace App\Exceptions\Delivery;

use RuntimeException;
use Throwable;

/**
 * A radar send failed and no message left (WP-46, thrown by the sender of WP-57; the rules are `RadarSender`'s):
 * `permanent` for a failure no retry mends (the user blocked the bot, the chat is gone), else transient (the request
 * could not be sent at all, or Telegram answered that it did not take the message) — never a timeout or a dropped
 * connection after the request was written, whose outcome is unknown. `reason` is a short code of at most 32
 * characters kept in `radar_outbox.fail_reason`, never Telegram's text; it carries no personal data.
 */
class SendFailed extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly bool $permanent, ?Throwable $previous = null)
    {
        parent::__construct("A radar send failed: {$reason}.", previous: $previous);
    }
}
