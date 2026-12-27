<?php

namespace App\Services\Matching;

use App\Enums\ChannelListingStatus;
use App\Enums\Deal;
use App\Models\ChannelListing;
use App\Services\Listings\AuthorKey;
use Illuminate\Support\Facades\Config;

/** @phpstan-type Evidence array{rule: string, facts: list<string>} */
final class MatchRules
{
    /** @return Evidence|null */
    public function evidence(#[\SensitiveParameter] ChannelListing $a, #[\SensitiveParameter] ChannelListing $b): ?array
    {
        if ($a->status !== ChannelListingStatus::Active || $b->status !== ChannelListingStatus::Active
            || $a->deal !== $b->deal || $a->type !== $b->type || $a->city !== $b->city
            || ($a->district_code !== null && $b->district_code !== null && $a->district_code !== $b->district_code)
            || ($a->rooms !== null && $b->rooms !== null && $a->rooms !== $b->rooms)
            || ($a->floor !== null && $b->floor !== null && $a->floor !== $b->floor)) {
            return null;
        }

        $area = Config::integer('matching.area_percent');
        $price = Config::integer($a->deal === Deal::Sale ? 'matching.sale_percent' : 'matching.rent_percent');
        if (self::apart($a->area_m2, $b->area_m2, $area) || self::apart($a->land_sotka, $b->land_sotka, $area)
            || self::apart($a->price_usd, $b->price_usd, $price)
            || ($a->currency !== null && $a->currency === $b->currency && self::apart($a->price, $b->price, $price))) {
            return null;
        }

        $author = filled($a->author_key) && $a->author_key === $b->author_key;
        $rooms = $a->rooms !== null && $a->rooms === $b->rooms;
        $district = filled($a->district_code) && $a->district_code === $b->district_code;
        $floor = $a->floor !== null && $a->floor === $b->floor;
        $areaKnown = ($a->area_m2 !== null && $b->area_m2 !== null) || ($a->land_sotka !== null && $b->land_sotka !== null);
        $shared = count(array_intersect($a->photos->pluck('source_key')->all(), $b->photos->pluck('source_key')->all()));

        if ($author && str_starts_with((string) $a->author_key, AuthorKey::PHONE) && $rooms && $district && ($floor || $areaKnown || $shared > 0)) {
            $facts = ['phone', 'rooms', 'district'];
            if ($floor) {
                $facts[] = 'floor';
            }
            if ($areaKnown) {
                $facts[] = 'area';
            }
            if ($shared > 0) {
                $facts[] = 'photo';
            }

            return ['rule' => 'phone', 'facts' => $facts];
        }
        if (filled($a->duplicate_group) && $a->duplicate_group === $b->duplicate_group
            && $a->sourceListing->source_id === $b->sourceListing->source_id && ($author || $shared > 0)) {
            return ['rule' => 'group', 'facts' => ['source_group', $author ? 'author' : 'photo']];
        }
        if ($rooms && $shared >= Config::integer('matching.shared_photos')) {
            return ['rule' => 'photos', 'facts' => ['photos', 'rooms']];
        }

        return null;
    }

    /** Use the smaller value as the base in both directions. Areas have at most two decimal places. */
    private static function apart(int|string|null $a, int|string|null $b, int $percent): bool
    {
        if ($a === null || $b === null) {
            return false;
        }

        $left = (int) round((float) $a * 100);
        $right = (int) round((float) $b * 100);

        return abs($left - $right) * 100 > min($left, $right) * $percent;
    }
}
