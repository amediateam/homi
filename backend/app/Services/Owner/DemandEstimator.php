<?php

namespace App\Services\Owner;

use App\Enums\Currency;
use App\Enums\Deal;
use App\Models\RadarFilterSet;
use App\Services\Owner\Data\OwnerDemand;
use App\Services\Owner\Data\OwnerListingForm;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * The answer of `GET /owner/demand` (WP-84 part B, "Harvested medians and demand"; DEC-84, DEV-063).
 *
 * - `count` / `few`: the active radars whose filter set (`radar_filter_sets`, WP-46) takes the flat by
 *   `DemandMatcher::matches()`, counted per set over the radars it `holds()` (a polygon twin is its own set). `n` ≥
 *   `owner.demand.exact_from` → `count: n`; 1 … below it → `count: null`, `few: true`; 0 → `count: 0`. While
 *   `radar.creation_enabled` is off (DEC-51) the answer is `0` and no radar is read.
 * - The answer (never `n`) is cached `owner.demand.cache_minutes` per city, district, rooms, room and price band of
 *   50 USD; the flat is matched at the band's lower bound, so the answer is a function of the cache key alone. A query
 *   has no point, so a radar drawn as a polygon never counts. Nothing logs `n`.
 * - `usual_low_usd` / `usual_high_usd`: the harvested median (`MedianBook`) × 0.9 and × 1.1, rounded to whole USD;
 *   both `null` without a median, or without rooms.
 *
 * A `UZS` price is converted with the reference rate (`rates.usd_uzs`) by `OwnerListingService::priceUsd()`.
 */
final readonly class DemandEstimator
{
    /** The price band of the cache, USD. */
    public const int BAND_USD = 50;

    public function __construct(private OwnerListingService $listings) {}

    public function estimate(string $city, ?string $district, ?int $rooms, bool $room, ?int $price, Currency $currency): OwnerDemand
    {
        $flatRooms = $room ? 1 : $rooms;
        $median = $flatRooms === null ? null : MedianBook::for($city, $district, $flatRooms);
        [$count, $few] = $this->answer($city, $district, $rooms, $room, $this->listings->priceUsd($price, $currency));

        return new OwnerDemand(
            count: $count,
            few: $few,
            usualLowUsd: $median === null ? null : (int) round($median->value_usd * 0.9),
            usualHighUsd: $median === null ? null : (int) round($median->value_usd * 1.1),
        );
    }

    /**
     * The cached answer.
     *
     * @return array{0: int|null, 1: bool}
     */
    private function answer(string $city, ?string $district, ?int $rooms, bool $room, ?int $priceUsd): array
    {
        if (! Config::boolean('radar.creation_enabled')) {
            return [0, false];
        }

        $band = $priceUsd === null ? null : intdiv($priceUsd, self::BAND_USD);
        $key = 'owner:demand:'.hash('sha256', json_encode([$city, $district, $room ? null : $rooms, $room, $band], JSON_THROW_ON_ERROR));

        /** @var array{count: int|null, few: bool} $answer */
        $answer = Cache::remember($key, Config::integer('owner.demand.cache_minutes') * 60, function () use ($city, $district, $rooms, $room, $band): array {
            $n = $this->matching($city, $district, $rooms, $room, $band === null ? null : $band * self::BAND_USD);

            return match (true) {
                $n >= Config::integer('owner.demand.exact_from') => ['count' => $n, 'few' => false],
                $n >= 1 => ['count' => null, 'few' => true],
                default => ['count' => 0, 'few' => false],
            };
        });

        return [$answer['count'], $answer['few']];
    }

    /** How many active radars take the flat. */
    private function matching(string $city, ?string $district, ?int $rooms, bool $room, ?int $priceUsd): int
    {
        $form = new OwnerListingForm(
            city: $city, districtCode: $district, landmark: null, lat: null, lon: null, room: $room, rooms: $room ? null : $rooms,
            areaM2: null, floor: null, floorsTotal: null, price: $priceUsd, currency: Currency::Usd, renovation: null,
            furniture: null, tenants: [], pets: null, description: null,
        );
        $flatRooms = $room ? 1 : $rooms;
        $median = $flatRooms === null ? null : MedianBook::for($city, $district, $flatRooms);
        $n = 0;

        $sets = RadarFilterSet::query()->withActiveRadar()->where('city', $city)->where('deal', Deal::RentLong->value)->get();

        foreach ($sets as $set) {
            try {
                $filters = $set->searchFilters();
            } catch (Throwable) {
                continue;
            }

            if (! DemandMatcher::matches($filters, $form, null, $median)) {
                continue;
            }

            $n += $filters->polygon === null
                ? $set->activeRadars()->count()
                : $set->activeRadars()->get()->filter(function ($radar) use ($set): bool {
                    try {
                        return $set->holds($radar);
                    } catch (Throwable) {
                        return false;
                    }
                })->count();
        }

        return $n;
    }
}
