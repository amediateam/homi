<?php

namespace App\Services\Owner;

use App\Models\HarvestedMedian;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

/**
 * The harvested legacy median of a flat (WP-84 part B, "Harvested medians and demand"): the district row, else the city
 * row (`district_code` `''`), each ignored when its `updated` is older than `owner.medians.max_age_days` days in
 * Asia/Tashkent. `rooms` is the listing's rooms, `1` for a room.
 */
final class MedianBook
{
    public const string TIMEZONE = 'Asia/Tashkent';

    public static function for(string $city, ?string $district, int $rooms, string $deal = 'rent_long'): ?HarvestedMedian
    {
        $scopes = $district !== null && $district !== '' ? [$district, ''] : [''];
        $rows = HarvestedMedian::query()
            ->where('city', $city)->whereIn('district_code', $scopes)->where('rooms', $rooms)->where('deal', $deal)
            ->get();

        return self::pick($rows->all(), $district, $rooms);
    }

    /**
     * Every median row of a city and deal, for a caller that looks up many flats of one city (WP-86's mixed feed):
     * one query, then `pick()` per flat by the rule of `for()`.
     *
     * @return array<int, HarvestedMedian>
     */
    public static function forCity(string $city, string $deal = 'rent_long'): array
    {
        return HarvestedMedian::query()->where('city', $city)->where('deal', $deal)->get()->all();
    }

    /**
     * The rule of `for()` over rows already read: the district row, else the city row, each ignored when it is older
     * than `oldestKept()`.
     *
     * @param  array<int, HarvestedMedian>  $rows  rows of one city and deal
     */
    public static function pick(array $rows, ?string $district, int $rooms): ?HarvestedMedian
    {
        $oldest = self::oldestKept();

        foreach ($district !== null && $district !== '' ? [$district, ''] : [''] as $scope) {
            foreach ($rows as $median) {
                if ($median->district_code === $scope && $median->rooms === $rooms && $median->updated->greaterThanOrEqualTo($oldest)) {
                    return $median;
                }
            }
        }

        return null;
    }

    /** The oldest `updated` still kept: today in Asia/Tashkent less `owner.medians.max_age_days` days, at midnight. */
    public static function oldestKept(): CarbonImmutable
    {
        $today = CarbonImmutable::now(self::TIMEZONE)->toDateString();

        return CarbonImmutable::parse($today)->subDays(Config::integer('owner.medians.max_age_days'));
    }
}
