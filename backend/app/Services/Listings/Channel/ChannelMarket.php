<?php

namespace App\Services\Listings\Channel;

use App\Enums\Deal;
use App\Enums\PropertyType;
use App\Models\ChannelListing;
use App\Models\HarvestedMedian;
use App\Services\Owner\MarketVerdict;
use App\Services\Owner\MedianBook;

/** One median book per city for the duration of a single search or batch of cards. */
final class ChannelMarket
{
    /** @param  array<string, array<int, HarvestedMedian>>  $books  books already read, by city */
    public function __construct(private array $books = []) {}

    /** @return array{median: HarvestedMedian, delta: float, tone: ?string}|null */
    public function verdict(#[\SensitiveParameter] ChannelListing $listing): ?array
    {
        if ($listing->deal !== Deal::RentLong || $listing->type !== PropertyType::Apartment || $listing->price_usd === null || $listing->rooms === null) {
            return null;
        }

        $book = $this->books[$listing->city] ??= MedianBook::forCity($listing->city);
        $median = MedianBook::pick($book, $listing->district_code, $listing->rooms);

        return $median === null ? null : ['median' => $median] + MarketVerdict::for($listing->price_usd, $median);
    }
}
