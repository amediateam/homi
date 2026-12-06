<?php

namespace App\Telegram\Rendering;

use Illuminate\Support\HtmlString;

/**
 * The first-radar tip (WP-54, BOT-053, TXT-BOT-036 … TXT-BOT-038): `tip.body`, then the delivery question with the
 * user's digest hours — or, once answered, `tip.instant` (`⚡ Сразу`) or `tip.digest_chosen` (`📬 Подборкой`, with the
 * hours) in its place.
 */
final class FirstRadarTipMessage
{
    /** @param  'in'|'dg'|null  $answer */
    public static function text(string $locale, string $times, ?string $answer = null): HtmlString
    {
        $last = match ($answer) {
            'in' => BotText::get('tip.instant', [], $locale),
            'dg' => BotText::get('tip.digest_chosen', ['times' => $times], $locale),
            default => BotText::get('tip.delivery', ['times' => $times], $locale),
        };

        return Html::raw(BotText::get('tip.body', [], $locale)."\n\n".$last);
    }

    /**
     * The digest hours as the tip writes them: `09:00, 19:00`.
     *
     * @param  list<int>  $hours
     */
    public static function times(array $hours): string
    {
        return implode(', ', array_map(static fn (int $hour): string => sprintf('%02d:00', $hour), $hours));
    }
}
