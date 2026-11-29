<?php

namespace App\Exceptions\Analytics;

use RuntimeException;

/**
 * PostHog did not take a request that may succeed later (WP-47): a connection failure, or an answer `404`, `408`,
 * `429` or `5xx`, after which the PostHog documentation says to retry with the same event ids and request id. The
 * message names the status only, never a key or a body, so it is safe in a log and in `failed_jobs`.
 */
final class PostHogUnavailable extends RuntimeException
{
    public static function status(int $status): self
    {
        return new self("PostHog answered {$status}; the request may be retried.");
    }

    public static function connection(): self
    {
        return new self('PostHog could not be reached; the request may be retried.');
    }
}
