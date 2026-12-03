<?php

namespace App\Services\Privacy\Erasers;

use App\Models\User;
use App\Services\Privacy\Contracts\CustomEraser;

/**
 * The `telegram_updates` rows of the user's Telegram id (WP-47). Today the table holds only `bot_id`, `update_id` and the
 * raw `payload`, and the webhook is a fail-closed stub that stores nothing, so there is nothing to find and this
 * removes nothing; WP-50 owns the ledger of updates and replaces it with the delete of the user's rows (SEC-REQ-037).
 */
final class TelegramUpdatesEraser implements CustomEraser
{
    public function erase(User $user): int
    {
        return 0;
    }
}
