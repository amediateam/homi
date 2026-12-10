<?php

namespace App\Telegram\Keyboards;

use App\Enums\Personal\FoundTrigger;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Rendering\BotText;

/**
 * The keyboards of the poll «Нашли жильё?» (WP-55, BOT-069, BOT-070): the four answers two per row (BTN-061 …
 * BTN-064, `k1:fp:<p or d>:<hm, el, se or st>`, the trigger the only context — `found_answers` has no radar column)
 * and the seven places of «Где нашли?» two per row (BTN-065, `k1:fp:w:<tg, ol, si, ag, fr, st or ot>`).
 */
final class FoundPollKeyboard
{
    /** @var array<string, string> answer code => catalogue key under `found.answers` */
    public const array ANSWERS = ['hm' => 'here', 'el' => 'elsewhere', 'se' => 'searching', 'st' => 'stopped'];

    /** @var array<string, string> place code => catalogue key under `found.where_options` */
    public const array PLACES = ['tg' => 'telegram', 'ol' => 'olx', 'si' => 'site', 'ag' => 'agent', 'fr' => 'friends', 'st' => 'street', 'ot' => 'other'];

    public static function ask(FoundTrigger $trigger, string $locale): InlineKeyboard
    {
        $keyboard = InlineKeyboard::make()->maxPerRow(2);

        foreach (self::ANSWERS as $code => $key) {
            $keyboard->callback(BotText::plain('found.answers.'.$key, [], $locale), CallbackCodec::encode('fp', $trigger === FoundTrigger::Delete ? 'd' : 'p', $code));
        }

        return $keyboard;
    }

    public static function where(string $locale): InlineKeyboard
    {
        $keyboard = InlineKeyboard::make()->maxPerRow(2);

        foreach (self::PLACES as $code => $key) {
            $keyboard->callback(BotText::plain('found.where_options.'.$key, [], $locale), CallbackCodec::encode('fp', 'w', $code));
        }

        return $keyboard;
    }
}
