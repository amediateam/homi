<?php

namespace App\Telegram\Rendering;

use App\Models\Radar;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\HtmlString;

/**
 * The texts of the radar screens and the poll «Нашли жильё?» (WP-55), made here because only `App\Telegram\Rendering`
 * makes trusted HTML: catalogue texts and paragraphs of them, the radar list's head (TXT-BOT-057, TXT-BOT-058), a text
 * under the radar's title (DEV-033's rule list) and the message of a saved edit (TXT-BOT-034, `radar.updated_paused`,
 * `radar.updated` with `bot.dev031`).
 */
final class RadarScreenText
{
    /** @param  array<string, string|int|float|HtmlString>  $params */
    public static function text(string $key, string $locale, array $params = []): HtmlString
    {
        return Html::raw(BotText::get($key, $params, $locale));
    }

    /** @param  list<string>  $keys  catalogue keys, one paragraph each */
    public static function paragraphs(array $keys, string $locale): HtmlString
    {
        return Html::raw(implode("\n\n", array_map(static fn (string $key): string => BotText::get($key, [], $locale), $keys)));
    }

    /** The list's head: TXT-BOT-057 without radars, else `📡 Радар (k из max)` and the hint (TXT-BOT-058). */
    public static function list(int $radars, int $active, string $locale): HtmlString
    {
        if ($radars === 0) {
            return self::text('subs.empty', $locale);
        }

        return Html::raw(BotText::get('subs.list_title', ['k' => (string) $active, 'max' => (string) Config::integer('radar.max')], $locale)."\n\n".BotText::get('subs.list_hint', [], $locale));
    }

    /** The radar's title (escaped), then a catalogue text. */
    public static function underTitle(Radar $radar, string $key, string $locale): HtmlString
    {
        return Html::raw(Html::escape(RadarTitle::of($radar, $locale))."\n\n".BotText::get($key, [], $locale));
    }

    /**
     * The message a saved edit becomes (WP-55): an active radar's TXT-BOT-034 with the count of listings not sent
     * before, as legacy — without the count paragraph when there are none, since «пока нет» would be untrue for a
     * radar whose matches were all sent already; a paused radar's `radar.updated_paused` with the paused status line (Q-BOT-030); with
     * `bot.dev031` on, `radar.updated` with the real status line for both (LB-BOT-021).
     *
     * @param  list<string>  $rows  the summary rows, catalogue HTML
     * @param  string  $status  the catalogue key of the status line (`RadarCardRenderer::statusKey()`)
     */
    public static function editSaved(array $rows, bool $active, int $count, string $status, string $locale): HtmlString
    {
        if (Config::get('bot.dev031') !== true) {
            return $active
                ? RadarSavedMessage::text($rows, $count > 0 ? $count : null, $locale)
                : Html::raw(BotText::get('radar.updated_paused', [], $locale)."\n".BotText::get('subs.card.status_paused', [], $locale)."\n\n".implode("\n", $rows));
        }

        $paragraphs = [BotText::get('radar.updated', [], $locale)."\n".BotText::get($status, [], $locale), implode("\n", $rows)];

        if ($active && $count > 0) {
            $paragraphs[] = BotText::get('radar.saved_matches', ['n' => (string) $count], $locale);
        }

        return Html::raw(implode("\n\n", $paragraphs));
    }
}
