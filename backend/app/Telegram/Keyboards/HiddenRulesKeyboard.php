<?php

namespace App\Telegram\Keyboards;

use App\Models\Radar;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Rendering\BotText;

/**
 * The hide rules of a radar as a list (WP-55, DEV-033, behind `bot.dev033`): one `✖ <rule>` button per rule, oldest
 * first (`k1:sb:<radar>:rr:<rule id in base 36>`), then `🙉 Показать всё скрытое` (`ra`, which asks first) and
 * `◀️ Назад` to the radar card (`op`).
 */
final class HiddenRulesKeyboard
{
    /** @param  array<int, string>  $rules  rule id => its plain name (`RadarCardRenderer::ruleName()`), in order */
    public static function for(Radar $radar, array $rules, string $locale): InlineKeyboard
    {
        $keyboard = InlineKeyboard::make();

        foreach ($rules as $id => $name) {
            $keyboard->callback(BotText::plain('subs.buttons.remove_rule', ['rule' => $name], $locale), CallbackCodec::encode('sb', $radar->id, 'rr', CallbackCodec::toBase36($id)))->row();
        }

        return $keyboard
            ->callback(BotText::plain('subs.buttons.unhide_all', [], $locale), CallbackCodec::encode('sb', $radar->id, 'ra'))->row()
            ->callback(BotText::plain('buttons.back', [], $locale), CallbackCodec::encode('sb', $radar->id, 'op'));
    }
}
