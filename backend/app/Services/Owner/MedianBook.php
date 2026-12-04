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
        $oldest = self::oldestKept();
        $scopes = $district !== null && $district !== '' ? [$district, ''] : [''];

        foreach ($scopes as $scope) {
            $median = HarvestedMedian::query()
                ->where('city', $city)->where('district_code', $scope)->where('rooms', $rooms)->where('deal', $deal)
                ->first();

            if ($median !== null && $median->updated->greaterThanOrEqualTo($oldest)) {
                return $median;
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
