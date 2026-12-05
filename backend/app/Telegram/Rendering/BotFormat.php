<?php

namespace App\Telegram\Rendering;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Numbers, money and times of the bot's texts (WP-51, BR-BOT-008): `ru` and `uz` group thousands with a space
 * (`18 657`, `$1 000`), `en` with a comma (`18,657`); every date and time is shown in Asia/Tashkent. A catalogue never
 * formats a number: renderers pass the result of these methods as parameters.
 *
 * No earlier package has a shared server-side display formatter (`NativeListingPresenter` keeps its own private rules
 * for the API), so these are the bot's rules; WP-53 may move both onto one class.
 */
final class BotFormat
{
    public const string TIMEZONE = 'Asia/Tashkent';

    public static function number(int|float $value, string $locale): string
    {
        return number_format((float) round($value), 0, '.', $locale === 'en' ? ',' : ' ');
    }

    /** An amount in US dollars: `$1 000` (`ru`, `uz`), `$1,000` (`en`). */
    public static function money(int $dollars, string $locale): string
    {
        return '$'.self::number($dollars, $locale);
    }

    /** A moment in Asia/Tashkent, by default as the starter list writes it (`30.10 17:00`). */
    public static function dateTime(DateTimeInterface $at, string $pattern = 'd.m H:i'): string
    {
        return CarbonImmutable::instance($at)->setTimezone(self::TIMEZONE)->format($pattern);
    }
}
