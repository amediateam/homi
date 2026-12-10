<?php

namespace App\Telegram\Keyboards;

use App\Enums\RadarMode;
use App\Models\Radar;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Rendering\BotText;
use Illuminate\Support\Facades\Config;

/**
 * The keyboard of a radar card (WP-55, BOT-065, legacy layout): `⏸ Пауза` (BTN-050) or `▶️ Включить` (BTN-051) ·
 * `✏️ Изменить` (BTN-055) / `📬 Присылать подборкой` (BTN-052) or `📡 Присылать сразу` (BTN-053) / `🙉 Показать
 * скрытое` (BTN-054, only with hide rules) / `🗑 Удалить` (BTN-057) · `◀️ К списку` (BTN-060). Data
 * `k1:sb:<radar>:<op>`; the list is `k1:sb:0:ls`. With `bot.dev033` on (DEV-033) the hidden-rules button reads
 * `🙈 Скрытое (N)` and opens the rule list (`hr`). No Mini App button (`04` Q-BOT-050 is open).
 */
final class RadarCardKeyboard
{
    public static function for(Radar $radar, int $rules, string $locale): InlineKeyboard
    {
        $data = static fn (string $op): string => CallbackCodec::encode('sb', $radar->id, $op);
        $keyboard = InlineKeyboard::make()
            ->callback(self::label($radar->active ? 'pause' : 'resume', $locale), $data($radar->active ? 'ps' : 'on'))
            ->callback(self::label('edit', $locale), $data('ed'))
            ->row()
            ->callback(self::label($radar->mode === RadarMode::Digest ? 'mode_instant' : 'mode_digest', $locale), $data($radar->mode === RadarMode::Digest ? 'in' : 'dg'))
            ->row();

        if ($rules > 0) {
            $keyboard = Config::get('bot.dev033') === true
                ? $keyboard->callback(BotText::plain('subs.buttons.hidden_count', ['n' => (string) $rules], $locale), $data('hr'))->row()
                : $keyboard->callback(self::label('show_hidden', $locale), $data('ra'))->row();
        }

        return $keyboard
            ->callback(self::label('delete', $locale), $data('dl'))
            ->callback(self::label('to_list', $locale), CallbackCodec::encode('sb', '0', 'ls'));
    }

    private static function label(string $key, string $locale): string
    {
        return BotText::plain('subs.buttons.'.$key, [], $locale);
    }
}
