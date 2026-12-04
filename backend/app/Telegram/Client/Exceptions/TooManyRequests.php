<?php

namespace App\Telegram\Client\Exceptions;

use App\Telegram\Client\TelegramException;
use Illuminate\Support\Facades\Config;

/**
 * `429` (WP-50): the bot sends faster than Telegram allows. The client never waits or retries; an interactive reply
 * may wait `retryAfter()` when it `fitsInteractiveWait()` (`telegram.http.max_retry_after`, 5 s), a bulk sender
 * releases its job for `retryAfter()` seconds (WP-57).
 */
final class TooManyRequests extends TelegramException
{
    /** The wait when Telegram names none: long, so a sender errs on the slow side. */
    public const int DEFAULT_RETRY_AFTER = 30;

    /** Seconds to wait before the next call: `parameters.retry_after`, at least 1, else `DEFAULT_RETRY_AFTER`. */
    public function retryAfter(): int
    {
        return $this->retryAfter === null ? self::DEFAULT_RETRY_AFTER : max(1, $this->retryAfter);
    }

    /** Whether an interactive reply may wait for it: `retryAfter()` is within `telegram.http.max_retry_after`. */
    public function fitsInteractiveWait(): bool
    {
        $limit = Config::get('telegram.http.max_retry_after');

        return $this->retryAfter() <= (is_numeric($limit) ? (int) $limit : 5);
    }
}
