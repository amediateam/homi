<?php

namespace App\Telegram\Keyboards;

use App\Models\Radar;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\RadarTitle;

/**
 * The keyboard of the radar list (WP-55, BOT-064): one button per radar in creation order (BTN-049, `▶️ <title>` or
 * `⏸ <title>`, the title cut to 60 characters, data `k1:sb:<radar>:op`), then `➕ Новый радар` (BTN-030, `k1:nw`). The
 * empty state has the last button only.
 */
final class RadarListKeyboard
{
    /**
     * @param  list<Radar>  $radars
     * @param  array<string, string>  $titles  radar id => title (`RadarTitle::many()`)
     */
    public static function for(array $radars, array $titles, string $locale): InlineKeyboard
    {
        $keyboard = InlineKeyboard::make();

        foreach ($radars as $radar) {
            $title = RadarTitle::button($titles[$radar->id] ?? '');
            $keyboard->callback(BotText::plain($radar->active ? 'subs.row_active' : 'subs.row_paused', ['title' => $title], $locale), CallbackCodec::encode('sb', $radar->id, 'op'))->row();
        }

        return $keyboard->callback(BotText::plain('buttons.new_radar', [], $locale), CallbackCodec::encode('nw'));
    }
}
