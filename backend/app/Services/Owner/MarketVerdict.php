<?php

namespace App\Services\Owner;

use App\Models\HarvestedMedian;

/**
 * The market verdict of an owner's price against a harvested median (WP-84 part B; BR-API-059): `delta` = (price −
 * median) / median, unrounded (a caller rounds what it shows; WP-86 reads its sign); `tone` `good` at −10 % or less,
 * `same` within ±10 %, `null` above, decided in integers. Rooms 1 … 5 are compared by rooms, never per m² (BR-API-060
 * does not apply).
 */
final class MarketVerdict
{
    /** @return array{delta: float, tone: ?string} */
    public static function for(int $priceUsd, HarvestedMedian $median): array
    {
        $value = max(1, $median->value_usd);
        $tone = match (true) {
            $priceUsd * 10 <= $value * 9 => 'good',
            $priceUsd * 10 <= $value * 11 => 'same',
            default => null,
        };

        return ['delta' => ($priceUsd - $value) / $value, 'tone' => $tone];
    }
}
