<?php

namespace App\Telegram\Keyboards;

use App\Support\Brand;
use App\Telegram\Rendering\BotText;

/**
 * The button to the support contact (WP-52, BTN-034, BOT-011): `✉️ Написать в поддержку`, a `url` button to
 * `https://t.me/<support username>`. Every link to the support contact in the bot is built here or by the `:support`
 * placeholder. While `Brand::support()` is empty or not a username (`[A-Za-z][A-Za-z0-9_]{4,31}`, SEC-REQ-019) there is
 * no button: `url()` is null and `addTo()` adds nothing.
 */
final class SupportButton
{
    public static function url(): ?string
    {
        return Brand::supportUrl();
    }

    /** Adds the button as a row of its own (`primary` style when asked), or nothing while no contact is configured. */
    public static function addTo(InlineKeyboard $keyboard, string $locale, bool $primary = false): InlineKeyboard
    {
        $url = self::url();

        if ($url === null) {
            return $keyboard;
        }

        $keyboard->row()->url(BotText::plain('buttons.write_support', [], $locale), $url);

        return $primary ? $keyboard->primary() : $keyboard;
    }

    /**
     * The button as a raw `inline_keyboard` row, for a sender that builds its markup by hand (the failure notice of the
     * router), or null.
     *
     * @return list<array{text: string, url: string}>|null
     */
    public static function row(string $locale): ?array
    {
        $url = self::url();

        return $url === null ? null : [['text' => BotText::plain('buttons.write_support', [], $locale), 'url' => $url]];
    }
}
