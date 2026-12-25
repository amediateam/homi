<?php

namespace App\Services\Owner;

use App\Enums\Currency;
use App\Enums\Deal;
use App\Models\RadarFilterSet;
use App\Services\Owner\Data\OwnerDemand;
use App\Services\Owner\Data\OwnerListingForm;
use App\Services\Search\SearchCities;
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
 * - The caller's own radars never count, so an owner cannot pad the count with radars of his own to read a small `n`.
 *   The answer (never `n`) is cached `owner.demand.cache_minutes` per caller, city, district (one key for every district
 *   the city's reference does not know), rooms, room and price band of 50 USD (a price above the plausible rent is the
 *   top band); the flat is matched at the band's lower bound, so the answer is a function of the cache key alone. A
 *   city no active radar's filter set names, itself or by a region that covers it (`SearchCities`; the list cached
 *   alike), answers `0` uncached. A query has no point, so a radar drawn as a polygon never counts. Nothing logs `n`.
 * - `usual_low_usd` / `usual_high_usd`: the harvested median (`MedianBook`) × 0.9 and × 1.1, rounded to whole USD;
 *   both `null` without a median, without rooms, or for a room (the medians are those of flats).
 *
 * A `UZS` price is converted with the reference rate (`rates.usd_uzs`) by `OwnerListingService::priceUsd()`.
 */
final readonly class DemandEstimator
{
    /** The price band of the cache, USD. */
    public const int BAND_USD = 50;

    /**
     * A district the city's reference does not know: no filter set can name it and no median is harvested for it, so
     * every such district gets the same answer, and they share one cache key.
     */
    private const string UNKNOWN_DISTRICT = '?';

    public function __construct(private OwnerListingService $listings) {}

    public function estimate(string $city, ?string $district, ?int $rooms, bool $room, ?int $price, Currency $currency, ?int $callerId = null): OwnerDemand
    {
        $median = $room || $rooms === null ? null : MedianBook::for($city, $district, $rooms);
        [$count, $few] = $this->answer($city, $district, $rooms, $room, $this->listings->priceUsd($price, $currency), $callerId);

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
    private function answer(string $city, ?string $district, ?int $rooms, bool $room, ?int $priceUsd, ?int $callerId): array
    {
        if (! Config::boolean('radar.creation_enabled') || array_intersect(SearchCities::reaching($city), $this->radarCities()) === []) {
            return [0, false];
        }

        $district = $district === null || in_array($district, $this->listings->districts($city) ?? [], true) ? $district : self::UNKNOWN_DISTRICT;
        $top = Config::array('owner.price_plausible.USD')[1] ?? null;
        $priceUsd = $priceUsd !== null && is_int($top) ? min($priceUsd, $top) : $priceUsd;
        $band = $priceUsd === null ? null : intdiv($priceUsd, self::BAND_USD);
        $key = 'owner:demand:'.hash('sha256', json_encode([$callerId, $city, $district, $room ? null : $rooms, $room, $band], JSON_THROW_ON_ERROR));

        /** @var array{count: int|null, few: bool} $answer */
        $answer = Cache::remember($key, Config::integer('owner.demand.cache_minutes') * 60, function () use ($city, $district, $rooms, $room, $band, $callerId): array {
            $n = $this->matching($city, $district, $rooms, $room, $band === null ? null : $band * self::BAND_USD, $callerId);

            return match (true) {
                $n >= Config::integer('owner.demand.exact_from') => ['count' => $n, 'few' => false],
                $n >= 1 => ['count' => null, 'few' => true],
                default => ['count' => 0, 'few' => false],
            };
        });

        return [$answer['count'], $answer['few']];
    }

    /**
     * The cities of the filter sets an active radar carries, cached like the answers: a city outside them answers `0`
     * without a cache entry of its own, so free city strings cannot fill the cache.
     *
     * @return list<string>
     */
    private function radarCities(): array
    {
        /** @var list<string> $cities */
        $cities = Cache::remember('owner:demand:cities', Config::integer('owner.demand.cache_minutes') * 60, fn (): array => RadarFilterSet::query()->withActiveRadar()->distinct()->pluck('city')->filter(fn (mixed $city): bool => is_string($city))->values()->all());

        return $cities;
    }

    /** How many active radars take the flat. */
    private function matching(string $city, ?string $district, ?int $rooms, bool $room, ?int $priceUsd, ?int $callerId): int
    {
        $form = new OwnerListingForm(
            city: $city, districtCode: $district, landmark: null, lat: null, lon: null, room: $room, rooms: $room ? null : $rooms,
            areaM2: null, floor: null, floorsTotal: null, price: $priceUsd, currency: Currency::Usd, renovation: null,
            furniture: null, tenants: [], pets: null, description: null,
        );
        $flatRooms = $room ? 1 : $rooms;
        $median = $flatRooms === null ? null : MedianBook::for($city, $district, $flatRooms);
        $n = 0;

        $sets = RadarFilterSet::query()->withActiveRadar()->whereIn('city', SearchCities::reaching($city))->where('deal', Deal::RentLong->value)->get();

        foreach ($sets as $set) {
            try {
                $filters = $set->searchFilters();
            } catch (Throwable) {
                continue;
            }

            if (! DemandMatcher::matches($filters, $form, null, $median)) {
                continue;
            }

            $radars = $set->activeRadars()->when($callerId !== null, fn ($query) => $query->where('user_id', '!=', $callerId));
            $n += $filters->polygon === null
                ? $radars->count()
                : $radars->get()->filter(function ($radar) use ($set): bool {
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
