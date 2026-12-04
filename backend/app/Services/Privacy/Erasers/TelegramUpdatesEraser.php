<?php

namespace App\Services\Privacy\Erasers;

use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Owner\PersonalWrites;
use App\Services\Privacy\Contracts\CustomEraser;

/**
 * The `telegram_updates` rows of the user's Telegram id (WP-47, WP-50; SEC-REQ-037, SEC-REQ-039, BR-BOT-094): every
 * ledger row whose `chat_id` is the user's private chat with the bot, which equals their Telegram user id, of every
 * bot. A user without a Telegram id has no such rows. The delete runs through `PersonalWrites`, so a failed one never
 * reports the id it was given.
 */
final class TelegramUpdatesEraser implements CustomEraser
{
    public function erase(User $user): int
    {
        $telegramId = $user->telegram_user_id;

        if ($telegramId === null) {
            return 0;
        }

        return PersonalWrites::run(fn (): int => TelegramUpdate::query()->forChat($telegramId)->delete());
    }
}
