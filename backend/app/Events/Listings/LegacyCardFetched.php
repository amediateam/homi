<?php

namespace App\Events\Listings;

use App\Services\Sources\Data\MarketComparison;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A full legacy card was read on a cache miss (WP-84 part B, "Harvested medians and demand"): raised by
 * `LegacyListingSource` where it files the card in `listing_refs`, so at most once a minute per listing, language and
 * currency. Carries the number legacy answered with, the matched district code, the rooms, the deal and the card's
 * market comparison (`null` without one); never the card's text, author or contact. `HarvestMedian` keeps the median.
 */
final class LegacyCardFetched
{
    use Dispatchable;

    public function __construct(
        public readonly int $number,
        public readonly ?string $districtCode,
        public readonly ?int $rooms,
        public readonly ?string $deal,
        public readonly ?MarketComparison $comparison,
    ) {}
}
