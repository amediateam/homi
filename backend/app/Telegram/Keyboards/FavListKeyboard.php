<?php

namespace App\Telegram\Keyboards;

use App\Services\Sources\Data\ListingSummary;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\ListingTitleLine;

/**
 * The keyboard of a `/fav` page (WP-53, section 10; BTN-066): one button per listing, `<position>. <title line>` cut to
 * 60 characters, opening its card (`k1:ln:<number>:f`); then `◀️` to the previous page and `▶️` to the next one
 * (`k1:fl:<page>`), each only when that page exists.
 */
final class FavListKeyboard
{
    /** The longest label of a list button. */
    public const int LABEL_LIMIT = 60;

    /** @param  list<ListingSummary>  $items  the page's listings, in order */
    public static function for(array $items, int $firstPosition, int $page, bool $next, string $locale): InlineKeyboard
    {
        $keyboard = InlineKeyboard::make();

        foreach ($items as $offset => $item) {
            $label = ($firstPosition + $offset).'. '.ListingTitleLine::plain($item);
            $keyboard->callback(self::cut($label), CallbackCodec::encode('ln', CallbackCodec::toBase36($item->number), 'f'))->row();
        }

        if ($page > 1) {
            $keyboard->callback(BotText::plain('fav.prev', [], $locale), CallbackCodec::encode('fl', CallbackCodec::toBase36($page - 1)));
        }

        if ($next) {
            $keyboard->callback(BotText::plain('fav.next', [], $locale), CallbackCodec::encode('fl', CallbackCodec::toBase36($page + 1)));
        }

        return $keyboard;
    }

    private static function cut(string $label): string
    {
        return mb_strlen($label) > self::LABEL_LIMIT ? rtrim(mb_substr($label, 0, self::LABEL_LIMIT - 1)).'…' : $label;
    }
}
