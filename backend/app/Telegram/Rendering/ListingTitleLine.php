<?php

namespace App\Telegram\Rendering;

use App\Services\Sources\Data\ListingSummary;
use Illuminate\Support\HtmlString;

/**
 * The one line that names a listing in the bot (WP-52, TXT-BOT-008; reused by WP-53 and WP-54): `<title> · <district>
 * · <price>` of a preview (`title`, `district.name`, `price.display`), in the locale and currency the preview was read
 * in. A missing district or price is left out with its separator. Escaped for Telegram's HTML, so it goes into a text
 * as it is.
 */
final class ListingTitleLine
{
    public static function for(ListingSummary $summary): HtmlString
    {
        $parts = array_filter(
            [$summary->title, $summary->districtName, $summary->price?->display],
            fn (?string $part): bool => $part !== null && trim($part) !== '',
        );

        return new HtmlString(implode(' · ', array_map(Html::escape(...), $parts)));
    }
}
