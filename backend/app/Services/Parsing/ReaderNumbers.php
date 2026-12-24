<?php

namespace App\Services\Parsing;

use App\Services\Listings\PhoneMasker;

/**
 * The phone numbers `PhoneMasker` does not read, for `PiiMasker::forReader()` only: a seeker who wants a way round the
 * contact rules spells his number with any separator and in any grouping. The text has ASCII digits. Groups of digits
 * with one to five characters between them that are no letter, digit or currency sign make a run, and a part of a run is
 * a phone when it is
 *
 * - 9 to 15 digits in a row;
 * - `998`, a known code (`PhoneMasker::CODES`) and seven digits, whatever the separators and the grouping;
 * - a code, three, two and two digits, ending in `000` too, alone or after an `8`; or three, three, two and two after a
 *   `7` or `8`, the second three not ending in `00` (`8 500 000, 20-25` is a price and dates). A comma or semicolon
 *   stands in every gap, in none, or in the first only: `90-100, 10-15` and `77, 650, 10-15` are lists;
 * - a code and seven digits in another grouping, alone or after an `8`: three threes (`901 234 567`) with no comma,
 *   semicolon or slash, any other (`9012 34567`, `90 12 345 67`) with one same separator that is none of them, nine
 *   single digits with one same separator. An amount stays: it ends in `000`, holds a group `000`, starts as `1 234 567`
 *   or with a year (`2027 10 500`), or every group of it ends in `0` (`5000-10000`, `500-550-600`).
 *
 * A date or a time of day (`14:30`, minutes in fives) ends a run. A number with a currency behind it, or behind the
 * range it opens, or with a currency sign in front stays. A number is hidden as `PhoneMasker` writes one.
 */
final class ReaderNumbers
{
    private const string GAP = '[^\p{L}\p{N}\p{Sc}]{1,5}';

    private const string RUN = '~\d++(?:'.self::GAP.'\d++)*+~u';

    /** `31.12.2026`, `31/12/26`, `31 12 2026`, `2026-12-31` (one separator, twice), and `14:30`. */
    private const string DATE = '~(?<![\d:])(?:[01]?\d|2[0-3]):[0-5][05](?![\d:])|(?<!\d)(?:(?:0?[1-9]|[12]\d|3[01])(?:([./\-])(?:0?[1-9]|1[0-2])\1(?:20)?[2-4]\d| (?:0?[1-9]|1[0-2]) 20[2-4]\d)|20[2-4]\d([.\-])(?:0[1-9]|1[0-2])\2(?:0[1-9]|[12]\d|3[01]))(?!\d)(?!\1\d)(?!\2\d)~u';

    /** A currency behind a number, or behind the end of the range the number opens. */
    private const string CURRENCY_AFTER = '~^\s{0,3}(?:[\-–—]\s?\d[\d ]{0,15})?(?:(?:сум(?:ов|а|у|ы)?|сўм|so[\'ʻʼ‘’`]?m|sum|uzs|usd|eur|руб|тыс|млн|mln|ming|уе)(?!\p{L})|у\.\s?е|долл|dollar|евро|\p{Sc})~iu';

    private const string CURRENCY_BEFORE = '~\p{Sc} ?$~u';

    /** What glues a number to a link, an e-mail or a handle in front of it. */
    private const string GLUED = '~[\p{L}_@/.=%&?#:+\-]$~u';

    private const int MIN_DIGITS = 9;

    private const int MAX_DIGITS = 15;

    /**
     * The text with these numbers hidden, `null` when a pattern fails.
     *
     * @param  bool  $glued  also those that may be a part of a link, which is better hidden whole first
     */
    public static function hide(#[\SensitiveParameter] string $text, bool $glued = true): ?string
    {
        // One ASCII letter for each byte of a date: the offsets hold in the text as well.
        $undated = preg_replace_callback(self::DATE, static fn (array $date): string => str_repeat('x', strlen($date[0])), $text);

        if ($undated === null || preg_match_all(self::RUN, $undated, $runs, PREG_OFFSET_CAPTURE) === false) {
            return null;
        }

        $hidden = '';
        $copied = 0;

        foreach ($runs[0] as [$run, $at]) {
            foreach (self::phones($run) as [$from, $to, $masked]) {
                $end = $at + $to;
                $start = $at + $from;
                $start -= $start > $copied && $text[$start - 1] === '+' ? 1 : 0;
                $before = substr($text, 0, $start);

                if (preg_match(self::CURRENCY_AFTER, mb_strcut($text, $end, 64)) === 1
                    || preg_match(self::CURRENCY_BEFORE, mb_strcut($before, max(0, $start - 8))) === 1
                    || (! $glued && preg_match(self::GLUED, mb_strcut($before, max(0, $start - 8))) === 1)) {
                    continue;
                }

                $hidden .= substr($text, $copied, $start - $copied).$masked;
                $copied = $end;
            }
        }

        return $hidden.substr($text, $copied);
    }

    /**
     * The phones of a run, from left to right: the spellings only a phone has first, then the other groupings in what
     * is left, and at each group the longest.
     *
     * @return list<array{0: int, 1: int, 2: string}> where it starts and ends in the run, and its masked form
     */
    private static function phones(#[\SensitiveParameter] string $run): array
    {
        if (preg_match_all('/\d/', $run) < self::MIN_DIGITS) {
            return [];
        }

        preg_match_all('/\d+/', $run, $matches, PREG_OFFSET_CAPTURE);
        $groups = $matches[0];
        $gaps = [];

        for ($i = 1; $i < count($groups); $i++) {
            $behind = $groups[$i - 1][1] + strlen($groups[$i - 1][0]);
            $gaps[] = substr($run, $behind, $groups[$i][1] - $behind);
        }

        $phones = [];
        $taken = [];

        foreach ([true, false] as $sure) {
            for ($first = 0; $first < count($groups); $first++) {
                $digits = '';
                $windows = [];

                for ($last = $first; $last < count($groups) && ! isset($taken[$last]); $last++) {
                    $digits .= $groups[$last][0];

                    if (strlen($digits) > self::MAX_DIGITS) {
                        break;
                    }

                    if (strlen($digits) >= self::MIN_DIGITS) {
                        $windows[$last] = $digits;
                    }
                }

                foreach (array_reverse($windows, true) as $last => $digits) {
                    $size = $last - $first + 1;
                    $parts = array_column(array_slice($groups, $first, $size), 0);
                    $between = array_slice($gaps, $first, $size - 1);

                    if (! ($sure ? self::isPhone($digits, $parts, $between) : self::mayBePhone($digits, $parts, $between))) {
                        continue;
                    }

                    $phones[$first] = [$groups[$first][1], $groups[$last][1] + strlen($groups[$last][0]), self::masked($digits)];
                    $taken += array_fill($first, $size, true);
                    $first = $last;

                    break;
                }
            }
        }

        ksort($phones);

        return array_values($phones);
    }

    /**
     * @param  list<string>  $groups
     * @param  list<string>  $gaps
     */
    private static function isPhone(#[\SensitiveParameter] string $digits, #[\SensitiveParameter] array $groups, array $gaps): bool
    {
        if ($gaps === []) {
            return true;
        }

        if (strlen($digits) === 12 && str_starts_with($digits, '998')) {
            return self::hasCode(substr($digits, 3));
        }

        $commas = array_keys(array_filter($gaps, static fn (string $gap): bool => strpbrk($gap, ',;') !== false));

        if ($commas !== [] && $commas !== [0] && count($commas) !== count($gaps)) {
            return false;
        }

        return match (self::shape($groups)) {
            '2-3-2-2' => self::hasCode($digits),
            '1-2-3-2-2' => $digits[0] === '8' && self::hasCode(substr($digits, 1)),
            '1-3-3-2-2' => in_array($digits[0], ['7', '8'], true) && ! str_ends_with($groups[2], '00'),
            default => false,
        };
    }

    /**
     * @param  list<string>  $groups
     * @param  list<string>  $gaps
     */
    private static function mayBePhone(#[\SensitiveParameter] string $digits, #[\SensitiveParameter] array $groups, array $gaps): bool
    {
        if ($groups[0] === '8' && strlen($digits) === self::MIN_DIGITS + 1) {
            return self::mayBePhone(substr($digits, 1), array_slice($groups, 1), array_slice($gaps, 1));
        }

        if (strlen($digits) !== self::MIN_DIGITS || ! self::hasCode($digits)) {
            return false;
        }

        $shape = self::shape($groups);
        $same = count(array_unique($gaps)) <= 1;

        if ($shape === '1-1-1-1-1-1-1-1-1') {
            return $same;
        }

        if (strpbrk(implode('', $gaps), ',;/') !== false || (! $same && $shape !== '3-3-3')) {
            return false;
        }

        $rounded = array_filter($groups, static fn (string $group): bool => ! str_ends_with($group, '0')) === [];

        $dated = count($groups) > 2 && preg_match('/^20[2-4]\d$/', $groups[0]) === 1;

        return ! $rounded && ! $dated && ! str_ends_with($digits, '000') && ! in_array('000', $groups, true) && ! str_starts_with($shape, '1-3-3');
    }

    /** @param  list<string>  $groups */
    private static function shape(#[\SensitiveParameter] array $groups): string
    {
        return implode('-', array_map(strlen(...), $groups));
    }

    /** Whether the digits are a national number: a known code and seven more. */
    private static function hasCode(#[\SensitiveParameter] string $digits): bool
    {
        return strlen($digits) === self::MIN_DIGITS && in_array(substr($digits, 0, 2), PhoneMasker::CODES, true);
    }

    private static function masked(#[\SensitiveParameter] string $digits): string
    {
        $national = match (strlen($digits)) {
            12 => str_starts_with($digits, '998') ? substr($digits, 3) : '',
            10 => $digits[0] === '8' ? substr($digits, 1) : '',
            default => $digits,
        };

        return (self::hasCode($national) ? '+998 ** *** ** ' : '+** *** ** ').substr($digits, -2);
    }
}
