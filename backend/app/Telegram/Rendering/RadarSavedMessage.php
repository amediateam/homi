<?php

namespace App\Telegram\Rendering;

use Illuminate\Support\HtmlString;

/**
 * The message a saved review becomes (WP-54, TXT-BOT-034): `✅ Радар включён`, the summary rows, then `Подходит уже
 * сейчас: N — список ниже…` — `radar.saved_none` when nothing matches yet (closed by specification). For a radar that
 * was on already (`existing`) the count paragraph is left out.
 */
final class RadarSavedMessage
{
    /**
     * @param  list<string>  $rows  the summary rows, catalogue HTML (`RadarSummaryRenderer::rows()`)
     * @param  int|null  $count  the starter's count; null for a radar that was on already
     */
    public static function text(array $rows, ?int $count, string $locale): HtmlString
    {
        $paragraphs = [BotText::get('radar.saved', [], $locale), implode("\n", $rows)];

        if ($count !== null) {
            $paragraphs[] = $count > 0 ? BotText::get('radar.saved_matches', ['n' => (string) $count], $locale) : BotText::get('radar.saved_none', [], $locale);
        }

        return Html::raw(implode("\n\n", $paragraphs));
    }
}
