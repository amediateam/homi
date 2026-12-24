<?php

namespace App\Services\Owner;

use App\Models\OwnerListing;
use App\Models\OwnerListingOpen;
use App\Services\Owner\Data\OwnerListingStats;
use App\Services\Requests\RequestCounts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The `stats` of an owner listing (WP-84 part B, "Stats of a listing"): `null` for a draft. `opened` the users who
 * opened it (`listing_views`), `favorites` (`favorites`), `sent` the radar deliveries (`radar_deliveries`, 0 while
 * radars are off), all by its number; `daily` the opens of the last 7 days in Asia/Tashkent, oldest first, today
 * last (`owner_listing_opens`); `days_listed` whole days since `published_at` there; `pending`, `requests` (all) and
 * `given` of its contact requests (WP-85, `RequestCounts`); `price_delta` and `price_tone` from the harvested median (`MedianBook`, `MarketVerdict`),
 * `null` without one and for a room (the medians are those of flats). The counts read the partial indexes on native numbers: their predicate is repeated as a literal,
 * so a plan for a bound number still uses them.
 */
final class OwnerStats
{
    public function __construct(private readonly RequestCounts $requests) {}

    private const string ZONE = 'Asia/Tashkent';

    /** The predicate of the partial indexes (`owner.native_number_floor`, `2026_12_04_100007_add_native_number_indexes`). */
    private const string NATIVE = 'listing_number >= 10000000';

    public function for(OwnerListing $listing): ?OwnerListingStats
    {
        if ($listing->number === null) {
            return null;
        }

        $number = $listing->number;
        $today = CarbonImmutable::now(self::ZONE)->startOfDay();
        $opens = OwnerListingOpen::query()->where('owner_listing_id', $listing->id)
            ->where('day', '>=', $today->subDays(6)->toDateString())->pluck('opens', 'day')
            ->mapWithKeys(fn (mixed $opens, mixed $day): array => [substr((string) $day, 0, 10) => (int) $opens]);
        $daily = [];
        $verdict = null;

        if (! $listing->room && $listing->city !== null && $listing->rooms !== null && $listing->price_usd !== null) {
            $median = MedianBook::for($listing->city, $listing->district_code, $listing->rooms);
            $verdict = $median === null ? null : MarketVerdict::for($listing->price_usd, $median);
        }

        for ($back = 6; $back >= 0; $back--) {
            $daily[] = $opens->get($today->subDays($back)->toDateString(), 0);
        }

        $requests = $this->requests->forListing($listing);

        return new OwnerListingStats(
            pending: $requests['pending'],
            requests: $requests['requests'],
            given: $requests['given'],
            sent: self::count('radar_deliveries', $number, $listing->user_id),
            opened: self::count('listing_views', $number, $listing->user_id),
            favorites: self::count('favorites', $number, $listing->user_id),
            daysListed: $listing->published_at === null ? null : (int) $listing->published_at->setTimezone(self::ZONE)->startOfDay()->diffInDays($today),
            daily: $daily,
            priceDelta: $verdict['delta'] ?? null,
            priceTone: $verdict['tone'] ?? null,
        );
    }

    /** The seekers' card reads of a published listing (`opened`), alone: the views of its public card (WP-86). */
    public static function views(OwnerListing $listing): int
    {
        return $listing->number === null ? 0 : self::count('listing_views', $listing->number, $listing->user_id);
    }

    /** The rows of `$table` with the native number, its owner's own (a read, a favourite, a delivery) aside. */
    private static function count(string $table, int $number, int $ownerId): int
    {
        return DB::table($table)->where('listing_number', $number)->whereRaw(self::NATIVE)->where('user_id', '!=', $ownerId)->count();
    }
}
