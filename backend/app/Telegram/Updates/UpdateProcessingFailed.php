<?php

namespace App\Telegram\Updates;

use RuntimeException;
use Throwable;

/**
 * What the ledger's job throws when its processor threw (WP-50, security review L5 and its re-review): a new exception
 * without a previous one, whose message is the original's class, file name and line only — never its message, which
 * may quote an update's text, a name, a username or a phone number in any spelling no mask can catch. So
 * `failed_jobs`, Horizon, the log, Telescope and the row's `error` record where it failed, never what it said.
 */
final class UpdateProcessingFailed extends RuntimeException
{
    public static function from(Throwable $e): self
    {
        return new self($e::class.' at '.basename($e->getFile()).':'.$e->getLine());
    }
}
