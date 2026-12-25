<?php

namespace App\Services\Listings;

use Closure;

/**
 * The one masker of phone numbers in listing texts (WP-12, DEC-52): the card never shows an author's number, only its
 * last two digits; `POST /listings/{number}/contact` is the one method that gives the number.
 *
 * - An Uzbek number — `+998`, `998` or `8` in front, or a known operator or city code (`CODES`, Tashkent's `78`
 *   included) or the old area code `371` (`AREA_CODES`) alone; its digits grouped as code, three and two and two (or
 *   four) — becomes `+998 ** *** ** NN`. Each gap allows up to three `SEPARATORS` (spaces, the no-break and thin
 *   spaces, hyphens and dashes, the minus sign, dots, underscores and brackets). A literal `+998` also accepts three
 *   groups of three national digits and allows up to five separators per gap, including slash and comma. `998` without
 *   the plus accepts three groups of three too (`998 901 234 567`, `998901 234 567`), but only behind a known code of
 *   `CODES` and never with a last group of `000`: that is a price behind a house or post number of 998
 *   (`дом 998 950 000 000 сум`). Three groups alone (`901 234 567`) stay, since prices, areas and post numbers are
 *   written so (KI-80).
 * - A ten-digit national number after the trunk `8` (`8 916 123 45 67`, `89161234567`, `8 (701) …`): Tashkent's old
 *   `8 371 …` becomes `+998 ** *** ** NN`, any other `+** *** ** NN`.
 * - Any other number written with `+` and 10 to 15 digits becomes `+** *** ** NN`.
 * - Prices, areas, floors, dates and post numbers stay: a number without a prefix needs a known code, a grouping of a
 *   phone, and it must not end in `000` (`900 000 000`, `950000000 сум` are prices). Slash and comma are separators
 *   only after a literal `+998`, so `3/9`, `54/30` and `1,200,000` stay as written.
 * - A number without `+` starts after anything but a digit or `+`: a slash (`+998…/+998…`) or asterisks (Markdown
 *   bold) too. A `+` starts a number wherever it stands (`кв45+998…`, `++998…`), so a price glued to a `+`
 *   (`2+1 850 000 000 сум`) reads as another country's number and is masked.
 * - Fullwidth digits (`９９８…`) are read as ASCII digits and written as ASCII; the fullwidth plus stays a sign like any
 *   other, so it never turns a number of WP-12's into a `+` number of another length.
 *
 * Two passes, repeated until the text no longer changes:
 *
 * 1. The numbers of the whole text, links included, so no link can hide a number glued to it
 *    (`https://t.me/chan,тел:(00) 765-43-21`).
 * 2. The links (`https://…`, `http://…`, and `t.me/…`, `telegram.me/…`, `wa.me/…`, `api.whatsapp.com/…` without a
 *    scheme, up to the next whitespace or masked number): a link `LinkGuard` keeps (read as `https`) stays as written,
 *    so a post link keeps its channel and post id; any other link keeps only its last two digits
 *    (`https://instagram.com/p/C********90/`): a WhatsApp link, a Telegram phone link, a link with nine digits.
 *
 * Every change of a round leaves fewer digits, so the rounds end; the last one changes nothing, so masking a masked
 * text changes nothing either (idempotent), and the masked form is fixed (`MASKED_PATTERN`), so a client can find a
 * masked number in a text (WP-26). A later round reads what an earlier one uncovered: the two digits a link kept
 * when a number is glued to them (`wa.me/**00 765 43 21`), and the last two digits of a masked number as the code of
 * the next (`+998 00 765 43 00 765 43 21`), as WP-12's masker did in one go. So no masked number needs a guard, and
 * WP-12's masker hides nothing this one leaves, on the text with ASCII digits (the test pins it against a frozen copy;
 * WP-12's `\d` read a fullwidth digit but its `000` rule did not, so it hid `76576500０`, a price here). A price, a
 * bare match ending in `000`, never hides a number that starts inside it (`/00   9990000 45`). A text not settled after
 * `MAX_ROUNDS` rounds — only a long chain of numbers each glued to the last two digits of the one before settles that
 * slowly — has every digit masked, which is final too. A text that is not UTF-8, or that a pattern cannot read, has
 * every digit masked as well. `AuthorLabel` (WP-44) and `PiiMasker` (WP-55) take the patterns from here; `LinkGuard`
 * and `AuthorKey` take `SEPARATORS` and `asciiDigits()`.
 */
final class PhoneMasker
{
    /** Operator codes of the mobile networks and the area codes of the regions of Uzbekistan. */
    public const array CODES = [
        '20', '33', '50', '55', '77', '88', '90', '91', '93', '94', '95', '97', '98', '99',
        '61', '62', '65', '66', '67', '69', '70', '71', '72', '73', '74', '75', '76', '78', '79',
    ];

    /** The three-digit area codes a bare number may start with: Tashkent's old `371`. */
    public const array AREA_CODES = ['371'];

    /** A masked number as this class writes it. */
    public const string MASKED_PATTERN = '/\+(?:998 )?\*\* \*\*\* \*\* \d{2}/';

    /**
     * The characters between the digit groups of a written number, as the body of a `/u` character class: space, tab,
     * no-break space (U+00A0), thin space (U+2009), narrow no-break space (U+202F), hyphen-minus, the hyphens and
     * dashes U+2010 … U+2014, the minus sign (U+2212), dot, underscore and brackets. Never a line break, a slash or a
     * comma.
     */
    public const string SEPARATORS = ' \t\-._()\x{00A0}\x{2009}\x{202F}\x{2010}-\x{2014}\x{2212}';

    /** Up to three separators between digit groups. */
    private const string SEPARATOR = '['.self::SEPARATORS.']{0,3}';

    /** The seven digits after the code: three, then two and two, or four. */
    private const string SUBSCRIBER = '\d{3}'.self::SEPARATOR.'(?:\d{2}'.self::SEPARATOR.'\d{2}|\d{4})';

    /** A number without `+` never starts right after a digit or a `+`. */
    private const string NOT_AFTER_DIGIT = '(?<![\d+])';

    /**
     * A link, or a link of Telegram or WhatsApp without a scheme, up to the next whitespace or masked number. `PiiMasker`
     * (WP-55) takes it too.
     */
    public const string LINK = '~(?:https?://|(?:www\.)?(?:t|telegram|wa)\.me/|api\.whatsapp\.com/)(?:(?!\+(?:998 )?\*\* )\S)*~iu';

    /** The rounds a text may take to settle; real texts take one or two (the second only confirms). */
    private const int MAX_ROUNDS = 16;

    /** The fullwidth digits, as ASCII. */
    private const array FULLWIDTH = [
        '０' => '0', '１' => '1', '２' => '2', '３' => '3', '４' => '4', '５' => '5', '６' => '6', '７' => '7', '８' => '8', '９' => '9',
    ];

    /**
     * @param  list<string>  $codes  the codes a number without a prefix may start with; tests add the synthetic `00`
     */
    public static function mask(#[\SensitiveParameter] string $text, array $codes = self::CODES): string
    {
        $text = self::asciiDigits($text);

        if (preg_match('//u', $text) !== 1) {
            return self::everyDigit($text);
        }

        $patterns = self::patterns($codes);
        $replace = static fn (string $number, bool $uzbek): string => ($uzbek ? '+998 ** *** ** ' : '+** *** ** ').self::lastTwo($number);

        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $masked = self::maskLinks(self::replaceWith($text, $patterns, $replace));

            if ($masked === null) {
                return self::everyDigit($text);
            }

            if ($masked === $text) {
                return $text;
            }

            $text = $masked;
        }

        return self::everyDigit($text);
    }

    /** The text with its fullwidth digits written in ASCII. */
    public static function asciiDigits(#[\SensitiveParameter] string $text): string
    {
        return strtr($text, self::FULLWIDTH);
    }

    /**
     * The four patterns of a number: with `+998`, `998` or `8` (`998` with a known code in triplets too); the
     * trunk `8` of a ten-digit national number; another country's with `+`; a bare code.
     *
     * @param  list<string>  $codes
     * @return array{prefixed: string, trunk: string, foreign: string, bare: string}
     */
    private static function patterns(array $codes): array
    {
        $quoted = array_map(fn (string $code): string => preg_quote($code, '/'), $codes);
        $bareCodes = implode('|', [...self::AREA_CODES, ...$quoted]);
        $national = self::SEPARATOR.'\d{2}'.self::SEPARATOR.self::SUBSCRIBER;
        $plus998Separator = '['.self::SEPARATORS.'\/,]{0,5}';
        $plus998National = str_replace(self::SEPARATOR, $plus998Separator, $national);
        $plus998Triplets = '(?:'.$plus998Separator.'\d{3}){3}';
        $triplets = '998'.self::SEPARATOR.'(?:'.implode('|', $quoted).')\d'.self::SEPARATOR.'\d{3}'.self::SEPARATOR.'(?!000)\d{3}';

        return [
            'prefixed' => '/(?:\+998(?:'.$plus998National.'|'.$plus998Triplets.')|'.self::NOT_AFTER_DIGIT.'(?:(?:998|8)'.$national.'|'.$triplets.'))(?!\d)/u',
            'trunk' => '/'.self::NOT_AFTER_DIGIT.'8'.self::SEPARATOR.'\(?\d{3}\)?'.self::SEPARATOR.'\d{3}'.self::SEPARATOR.'\d{2}'.self::SEPARATOR.'\d{2}(?!\d)/u',
            'foreign' => '/\+(?!998)\d(?:'.self::SEPARATOR.'\d){9,14}(?!\d)/u',
            'bare' => '/'.self::NOT_AFTER_DIGIT.'\(?(?:'.$bareCodes.')\)?'.self::SEPARATOR.self::SUBSCRIBER.'(?!\d)/u',
        ];
    }

    /**
     * The phone numbers of a text, each replaced by what `$replace` returns for it, in one pass and in the order of the
     * masker (with `+998`, `998` or `8`; after the trunk `8`; another country's with `+`; a bare code, never a price
     * ending in `000`); `null` when a pattern fails. The one list of phone forms of the code base: `mask()` writes the
     * masked form, and `PiiMasker` (WP-55) a placeholder. `$replace` receives the number as written and whether it is
     * Uzbek (a prefixed, a bare or an `8 371` number) or another country's. The text should have ASCII digits (`asciiDigits()`).
     *
     * @param  Closure(string, bool): string  $replace
     * @param  list<string>  $codes  the codes a number without a prefix may start with; tests add the synthetic `00`
     */
    public static function replaceNumbers(#[\SensitiveParameter] string $text, Closure $replace, array $codes = self::CODES): ?string
    {
        return self::replaceWith($text, self::patterns($codes), $replace);
    }

    /**
     * Pass 1: the numbers of the whole text, `null` when a pattern fails.
     *
     * @param  array{prefixed: string, trunk: string, foreign: string, bare: string}  $patterns
     * @param  Closure(string, bool): string  $replace
     */
    private static function replaceWith(#[\SensitiveParameter] string $text, array $patterns, Closure $replace): ?string
    {
        $text = preg_replace_callback($patterns['prefixed'], fn (array $match): string => $replace($match[0], true), $text);
        $text = $text === null ? null : preg_replace_callback($patterns['trunk'], fn (array $match): string => $replace($match[0], self::isUzbekTrunk($match[0])), $text);
        $text = $text === null ? null : preg_replace_callback($patterns['foreign'], fn (array $match): string => $replace($match[0], false), $text);

        return $text === null ? null : self::replaceBare($patterns['bare'], $text, $replace);
    }

    /**
     * The bare numbers of a text, `null` when the pattern fails. A match that ends in `000` is a price and stays, and
     * the search goes on from its next character, not from its end: a price must not hide a number that starts inside
     * it (`/00   9990000 45`).
     *
     * @param  Closure(string, bool): string  $replace
     */
    private static function replaceBare(string $pattern, #[\SensitiveParameter] string $text, Closure $replace): ?string
    {
        $masked = '';
        $copied = 0;
        $from = 0;

        while (($found = preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE, $from)) === 1) {
            [$number, $at] = $match[0];

            if (str_ends_with(self::digits($number), '000')) {
                $from = $at + strlen(mb_substr($number, 0, 1));

                continue;
            }

            $masked .= substr($text, $copied, $at - $copied).$replace($number, true);
            $copied = $from = $at + strlen($number);
        }

        return $found === false ? null : $masked.substr($text, $copied);
    }

    /** Pass 2: the links of the text, `null` when the pattern fails (or was given `null`). */
    private static function maskLinks(#[\SensitiveParameter] ?string $text): ?string
    {
        return $text === null ? null : preg_replace_callback(self::LINK, fn (array $match): string => self::maskLink($match[0]), $text);
    }

    /**
     * A link as written when `LinkGuard` keeps it (a link without a scheme or with `http` is judged as `https`), else
     * with every digit but the last two replaced by `*`. A masked link has two digits left, so it masks to itself.
     */
    private static function maskLink(#[\SensitiveParameter] string $link): string
    {
        $judged = 'https://'.(string) preg_replace('~^https?://~i', '', $link);

        return LinkGuard::safe($judged) !== null ? $link : (string) preg_replace('/\d(?=(?:\D*\d){2})/u', '*', $link);
    }

    /** A text the patterns cannot read (not UTF-8, or a pattern failed) with every digit replaced by `*`. */
    private static function everyDigit(#[\SensitiveParameter] string $text): string
    {
        return (string) preg_replace('/[0-9]/', '*', $text);
    }

    /** Whether a trunk number is Uzbek: one of the area codes after the `8` (`8 371 …`), else another country's. */
    private static function isUzbekTrunk(#[\SensitiveParameter] string $number): bool
    {
        return in_array(substr(self::digits($number), 1, 3), self::AREA_CODES, true);
    }

    private static function lastTwo(#[\SensitiveParameter] string $phone): string
    {
        return substr(self::digits($phone), -2);
    }

    private static function digits(#[\SensitiveParameter] string $phone): string
    {
        return (string) preg_replace('/\D/', '', $phone);
    }
}
