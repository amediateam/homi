<?php

namespace App\Services\Listings;

use App\Enums\ListingSort;
use App\Services\Sources\Data\ListingSummary;
use Carbon\CarbonImmutable;

/**
 * The comparable key of a feed item of either origin, and the order of two items, for the mixed feed (WP-86,
 * "Cross-source order"). A native item is presented with the same fields legacy fills, so one rule reads both:
 *
 * | Sort | Key | Direction |
 * | ---- | --- | --------- |
 * | `new` | `posted.at`, else `PostedWhenParser::parse(posted.when)` (Unix seconds) | descending |
 * | `cheap`, `expensive` | `price.usd`, else the dollar amount of `price.display` («$1 500») or `price.alt` («≈ $390») | ascending, descending |
 * | `deal` | `market.median_delta` | ascending |
 * | `center` | `center_km` | ascending |
 * | `ppm` | none: HOMI does not see legacy's value, and the cabinet has no sale | — |
 *
 * `null` is "no key". In `precedes()` an item without a key comes after every item with one; equal keys put the higher
 * number first, so the order is total. Only in the order by `new` does the merge (`OwnerListingMerge`) keep a legacy
 * item without a key ahead of the native items (the spec's "Cross-source order"). Legacy's previews may omit `usd`
 * (optional in `08` §1.8) while their price text still shows the dollar amount, so the text is read before an item
 * goes to the end of a price order (spec review of WP-86); a text without one — a price in sum only — is no key.
 */
final class FeedSortKey
{
    public static function of(ListingSort $sort, ListingSummary $item, ?CarbonImmutable $now = null): ?float
    {
        return match ($sort) {
            ListingSort::New => self::posted($item, $now),
            ListingSort::Cheap, ListingSort::Expensive => self::usd($item),
            ListingSort::Deal => $item->medianDelta,
            ListingSort::Center => $item->centerKm,
            ListingSort::Ppm => null,
        };
    }

    /** Whether the item with key `$a` and number `$numberA` comes before the one with `$b` and `$numberB`. */
    public static function precedes(ListingSort $sort, ?float $a, int $numberA, ?float $b, int $numberB): bool
    {
        if ($a === null || $b === null || $a === $b) {
            return match (true) {
                $a === null && $b !== null => false,
                $a !== null && $b === null => true,
                default => $numberA > $numberB,
            };
        }

        return self::descending($sort) ? $a > $b : $a < $b;
    }

    private static function descending(ListingSort $sort): bool
    {
        return $sort === ListingSort::New || $sort === ListingSort::Expensive;
    }

    private static function usd(ListingSummary $item): ?float
    {
        $price = $item->price;

        if ($price === null) {
            return null;
        }

        if ($price->usd !== null) {
            return (float) $price->usd;
        }

        foreach ([$price->display, $price->alt] as $text) {
            if ($text !== null && preg_match('/\$\s?(\d{1,3}(?:[ \x{00A0}\x{202F}]\d{3})+|\d+)(?!\d|[.,]\d)/u', $text, $amount) === 1) {
                return (float) preg_replace('/\D/', '', $amount[1]);
            }
        }

        return null;
    }

    private static function posted(ListingSummary $item, ?CarbonImmutable $now): ?float
    {
        $at = $item->postedAt === null ? null : PostedWhenParser::at($item->postedAt);
        $at ??= PostedWhenParser::parse($item->postedWhen, $now);

        return $at === null ? null : (float) $at->getTimestamp();
    }
}
