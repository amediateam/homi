<?php

namespace App\Services\Intake;

use IntlChar;

/**
 * Takes the numbers of a post's own contacts out of its text before the text is stored, however they are written there
 * (WP-105). `PhoneMasker` reads a number it does not know by its form and leaves triplets (`901 234 567`, KI-80), line
 * breaks and odd separators, because they may be prices. Here the number is known, so its digits are enough.
 */
final class ContactScrubber
{
    /** What may stand between two digits of one number: a few characters that are neither letters nor digits. */
    private const string GAP = '[^\p{L}\p{N}]{0,6}';

    /** @param  list<string>  $phones  as the collector sent them, `+` and digits */
    public static function scrub(#[\SensitiveParameter] ?string $text, #[\SensitiveParameter] array $phones): ?string
    {
        if ($text === null) {
            return null;
        }

        $text = self::plainDigits($text);
        foreach ($phones as $phone) {
            $digits = (string) preg_replace('/\D/', '', $phone);
            $uzbek = strlen($digits) === 12 && str_starts_with($digits, '998');
            $national = $uzbek ? substr($digits, 3) : $digits;
            if (strlen($national) < 7) {
                continue;
            }

            $prefix = $uzbek ? '(?:(?:(?:\+|00)'.self::GAP.')?9'.self::GAP.'9'.self::GAP.'8'.self::GAP.'|8'.self::GAP.')?' : '(?:(?:\+|00)'.self::GAP.')?';
            $pattern = '/(?<!\d)'.$prefix.implode(self::GAP, str_split($national)).'(?!\d)/u';
            $masked = ($uzbek ? '+998 ** *** ** ' : '+** *** ** ').substr($digits, -2);
            $text = preg_replace($pattern, $masked, $text) ?? (string) preg_replace('/\d/', '*', $text);
        }

        return $text;
    }

    /**
     * Digits of every script and font as ASCII, without the invisible characters and the keycap marks around them, and
     * with a plain space for a rare one, so that every later reader sees the number a person sees.
     */
    private static function plainDigits(#[\SensitiveParameter] string $text): string
    {
        $text = (string) preg_replace_callback('/(?![0-9])\p{Nd}/u', static fn (array $match): string => (string) IntlChar::charDigitValue($match[0]), $text);
        $text = (string) preg_replace('/(?<=[\d+])[\p{Cf}\x{FE0E}\x{FE0F}\x{20E3}]+|\p{Cf}+(?=[\d+])/u', '', $text);

        return (string) preg_replace('/(?<=\d)\p{Zs}+(?=\d)/u', ' ', $text);
    }
}
