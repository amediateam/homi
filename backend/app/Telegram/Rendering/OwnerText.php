<?php

namespace App\Telegram\Rendering;

use App\Enums\Owner\OwnerOutcome;
use Illuminate\Support\HtmlString;

/**
 * The texts of `/owner` (WP-56, TXT-BOT-076 … TXT-BOT-081) as trusted HTML: a verified outcome is `owner.verified` and
 * the outcome's paragraph (TXT-BOT-078), a refusal its paragraph alone; the status of a verified owner is
 * `owner.status` and `owner.no_listings` (TXT-BOT-079).
 */
final class OwnerText
{
    public static function text(string $key, string $locale): HtmlString
    {
        return Html::raw(BotText::get($key, [], $locale));
    }

    /** @param  int  $listings  the listings found with the number (`VerifiedWithListings` only; not reachable in Wave 1) */
    public static function outcome(OwnerOutcome $outcome, string $locale, int $listings = 0): HtmlString
    {
        $paragraph = BotText::get($outcome->textKey(), ['n' => BotFormat::number($listings, $locale)], $locale);

        return Html::raw($outcome->isVerified() ? BotText::get('owner.verified', [], $locale)."\n\n".$paragraph : $paragraph);
    }

    public static function status(string $locale): HtmlString
    {
        return Html::raw(BotText::get('owner.status', [], $locale)."\n\n".BotText::get('owner.no_listings', [], $locale));
    }
}
