<?php

namespace App\Telegram\Keyboards;

use App\Telegram\Callbacks\CallbackCodec;

/**
 * The number buttons of a list (WP-54, BTN-031): labels `1` … `N`, five per row, each `k1:ln:<number>:<origin>[:<radar
 * key>]` — WP-53's `OpenListingByNumber`, which sends the card as a new message and leaves the list alone.
 */
final class NumberGridKeyboard
{
    public const int PER_ROW = 5;

    /** @param  list<int>  $numbers  in the order of the list */
    public static function for(array $numbers, string $origin, ?string $radarKey): InlineKeyboard
    {
        $keyboard = InlineKeyboard::make()->maxPerRow(self::PER_ROW);

        foreach ($numbers as $index => $number) {
            $keyboard->callback((string) ($index + 1), CallbackCodec::encode('ln', CallbackCodec::toBase36($number), $origin, ...($radarKey === null ? [] : [$radarKey])));
        }

        return $keyboard;
    }
}
