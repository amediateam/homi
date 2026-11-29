<?php

namespace App\Exceptions\Analytics;

use RuntimeException;
use Throwable;

/**
 * An event of `POST /events` was stored in the action log, but forwarding it to PostHog failed (WP-47): the row stands.
 * `EventController` logs it apart from a write that stored nothing. The cause is the previous exception; the message
 * names nothing of the event.
 */
final class EventNotForwarded extends RuntimeException
{
    public function __construct(Throwable $previous)
    {
        parent::__construct('A stored event was not forwarded to PostHog.', 0, $previous);
    }
}
