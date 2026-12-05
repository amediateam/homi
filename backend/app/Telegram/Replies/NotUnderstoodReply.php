<?php

namespace App\Telegram\Replies;

use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Keyboards\SupportButton;
use App\Telegram\Rendering\BotText;

/**
 * The bot's answer to a message it cannot read (WP-52, BOT-057; TXT-BOT-043 owned by WP-55, which reuses it): the text
 * `freetext.not_understood` with `➕ Новый радар` (BTN-030, `k1:nw`) and `✉️ Написать в поддержку` (BTN-034), one
 * button per row; without a support contact the support row is left out.
 */
final class NotUnderstoodReply
{
    public static function for(string $locale): SendMessage
    {
        $keyboard = InlineKeyboard::make()->callback(BotText::plain('buttons.new_radar', [], $locale), 'k1:nw');

        return new SendMessage(BotText::get('freetext.not_understood', [], $locale), SupportButton::addTo($keyboard, $locale));
    }
}
