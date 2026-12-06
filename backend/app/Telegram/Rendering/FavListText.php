<?php

namespace App\Telegram\Rendering;

use App\Services\Sources\Data\ListingSummary;
use Illuminate\Support\HtmlString;

/**
 * The text of a `/fav` page (WP-53, section 10; TXT-BOT-073): the title with the count of the user's favourites, one
 * row `<position>. <title line> · @<channel>` per listing (`fav.row_plain` without a known channel), an empty line and
 * the footer; TXT-BOT-072 (`fav.empty`) without favourites. Titles and handles are escaped (SEC-REQ-020).
 */
final class FavListText
{
    /** @param  list<ListingSummary>  $items  the page's listings, in order */
    public static function page(array $items, int $firstPosition, int $total, string $locale): HtmlString
    {
        $rows = [];

        foreach ($items as $offset => $item) {
            $channel = $item->sourceRef?->channel;
            $params = ['i' => (string) ($firstPosition + $offset), 'title' => ListingTitleLine::for($item)];
            $rows[] = $channel === null
                ? BotText::get('fav.row_plain', $params, $locale)
                : BotText::get('fav.row', [...$params, 'channel' => '@'.$channel], $locale);
        }

        return Html::raw(implode("\n", [BotText::get('fav.title', ['n' => (string) $total], $locale), ...$rows])."\n\n".BotText::get('fav.footer', [], $locale));
    }

    public static function empty(string $locale): HtmlString
    {
        return Html::raw(BotText::get('fav.empty', [], $locale));
    }
}
