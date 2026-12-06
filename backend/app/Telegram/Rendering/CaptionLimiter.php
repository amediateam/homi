<?php

namespace App\Telegram\Rendering;

use Closure;

/**
 * Keeps a card within Telegram's limit (WP-53, "Rendering"): 1 024 visible units for a caption, 4 096 for a text,
 * counted as `Html::visibleLength()` counts (tags stripped, entities decoded, UTF-16 code units). The card is built by
 * the caller from the two texts that may be cut, as plain text — so a cut never falls inside a tag or an entity:
 *
 * 1. the quote of the post is cut to the longest prefix that fits, ending in `…`;
 * 2. when less than `MIN_QUOTE` characters of it would be left, it is dropped;
 * 3. then the summary is cut the same way (dropped below `MIN_SUMMARY`);
 * 4. what still does not fit is cut from its end by `Html::truncate()` — rows 1 and 2 stand first, so they are never
 *    cut while anything else is left.
 */
final class CaptionLimiter
{
    /** The fewest characters of a quote worth showing. */
    public const int MIN_QUOTE = 40;

    /** The fewest characters of a summary worth showing. */
    public const int MIN_SUMMARY = 20;

    private const string ELLIPSIS = '…';

    /** @param  Closure(?string, ?string): string  $build  the card's HTML from the quote and the summary (plain texts, escaped by the builder) */
    public static function fit(Closure $build, ?string $quote, ?string $summary, int $limit): string
    {
        $html = $build($quote, $summary);

        if (Html::visibleLength($html) <= $limit) {
            return $html;
        }

        if ($quote !== null) {
            $cut = self::longest(fn (string $prefix): string => $build($prefix, $summary), $quote, $limit, self::MIN_QUOTE);

            if ($cut !== null) {
                return $cut;
            }

            $quote = null;
            $html = $build(null, $summary);

            if (Html::visibleLength($html) <= $limit) {
                return $html;
            }
        }

        if ($summary !== null) {
            $cut = self::longest(fn (string $prefix): string => $build(null, $prefix), $summary, $limit, self::MIN_SUMMARY);

            if ($cut !== null) {
                return $cut;
            }

            $html = $build(null, null);
        }

        return Html::truncate($html, $limit);
    }

    /**
     * The card with the longest prefix of the text (at least `$min` characters, ending in `…`) that fits, else null.
     *
     * @param  Closure(string): string  $build
     */
    private static function longest(Closure $build, string $text, int $limit, int $min): ?string
    {
        $chars = mb_str_split($text);
        $low = $min;
        $high = count($chars) - 1;
        $best = null;

        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            $html = $build(rtrim(implode('', array_slice($chars, 0, $middle))).self::ELLIPSIS);

            if (Html::visibleLength($html) <= $limit) {
                $best = $html;
                $low = $middle + 1;
            } else {
                $high = $middle - 1;
            }
        }

        return $best;
    }
}
