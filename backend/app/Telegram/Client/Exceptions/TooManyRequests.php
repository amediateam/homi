<?php

namespace App\Telegram\Client\Exceptions;

use App\Telegram\Client\TelegramException;
use Illuminate\Support\Facades\Config;

/**
 * `429` (WP-50): the bot sends faster than Telegram allows. The client already waited and retried once the wait fit
 * `telegram.http.max_retry_after` (5 s) and its retry budget, so this reaches the caller when it did not (or the
 * client sends once, `withoutRetries()`): an interactive reply may still wait `retryAfter()` when it
 * `fitsInteractiveWait()`, a bulk sender releases its job for `retryAfter()` seconds (WP-57).
 */
final class TooManyRequests extends TelegramException
{
    /** The wait when Telegram names none: long, so a sender errs on the slow side. */
    public const int DEFAULT_RETRY_AFTER = 30;

    /**
     * Seconds to wait before the next call: `parameters.retry_after` between 1 and `MAX_RETRY_AFTER` (an hour), else
     * `DEFAULT_RETRY_AFTER`.
     */
    public function retryAfter(): int
    {
        return parent::retryAfter() ?? self::DEFAULT_RETRY_AFTER;
    }

    /** Whether an interactive reply may wait for it: `retryAfter()` is within `telegram.http.max_retry_after`. */
    public function fitsInteractiveWait(): bool
    {
        $limit = Config::get('telegram.http.max_retry_after');

        return $this->retryAfter() <= (is_numeric($limit) ? (int) $limit : 5);
    }
}
