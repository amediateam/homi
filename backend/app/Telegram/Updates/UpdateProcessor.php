<?php

namespace App\Telegram\Updates;

use App\Models\TelegramUpdate;
use Throwable;

/**
 * What the ledger's job hands a claimed update to (WP-50). This package binds `NullUpdateProcessor`; WP-51 binds its
 * router instead. `$update` is the stored update, already redacted by `UpdateRedactor::beforeStore()`.
 */
interface UpdateProcessor
{
    /**
     * Handles the update. An exception puts the row back to `received` and the job tries again, up to its budget.
     *
     * @param  array<array-key, mixed>  $update
     */
    public function process(array $update, TelegramUpdate $row): void;

    /**
     * Called once when the update has failed for good (tells the user, if anything). Must not throw: the job swallows
     * and logs whatever it throws.
     *
     * @param  array<array-key, mixed>  $update
     */
    public function failed(array $update, TelegramUpdate $row, Throwable $e): void;
}
