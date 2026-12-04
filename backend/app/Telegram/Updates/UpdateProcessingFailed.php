<?php

namespace App\Telegram\Updates;

use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use RuntimeException;
use Throwable;

/**
 * What the ledger's job throws when its processor threw (WP-50, security review L5): a new exception without a previous
 * one, whose message is the scrubbed `ProcessTelegramUpdateJob::describe()` of the original (its class and up to 200
 * characters with secrets, token-shaped strings and long digit runs replaced) and the original's file name and line.
 * So `failed_jobs`, Horizon, the log and Telescope record this one and never see the processor's raw message, which
 * may quote an update's text, a phone number or a chat id.
 */
final class UpdateProcessingFailed extends RuntimeException
{
    public static function from(Throwable $e): self
    {
        return new self(ProcessTelegramUpdateJob::describe($e).' ('.basename($e->getFile()).':'.$e->getLine().')');
    }
}
