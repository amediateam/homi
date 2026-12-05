<?php

namespace App\Telegram\Updates;

/**
 * What `UpdateLedger::accept()` did with an update (WP-50): stored it and queued its job, found it stored already
 * (Telegram delivered it again), or ignored it because its type is not one of `telegram.webhook.allowed_updates`.
 */
enum LedgerResult: string
{
    case Stored = 'stored';
    case Duplicate = 'duplicate';
    case Ignored = 'ignored';
}
