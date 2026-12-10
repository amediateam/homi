<?php

namespace App\Telegram\Keyboards;

/**
 * A yes · no question on one row (WP-55): the delete confirmation of a radar (`🗑 Да, удалить` with the style `danger`,
 * BTN-058 · `✖️ Отмена`, BTN-059) and, with `bot.dev033` on, «Показать всё скрытое» (DEV-033). Labels are plain
 * catalogue texts; the data are the caller's.
 */
final class ConfirmKeyboard
{
    public static function for(string $yesLabel, string $yesData, string $noLabel, string $noData, bool $danger = false): InlineKeyboard
    {
        $keyboard = InlineKeyboard::make()->callback($yesLabel, $yesData);

        if ($danger) {
            $keyboard->danger();
        }

        return $keyboard->callback($noLabel, $noData);
    }
}
