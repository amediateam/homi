<?php

namespace App\Services\Matching;

use App\Enums\ChannelListingStatus;
use App\Enums\Deal;
use App\Models\ChannelListing;
use App\Models\ChannelListingPhoto;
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

        // Without a phone the author key names the channel, and a public channel has many authors.
        $author = filled($a->author_key) && $a->author_key === $b->author_key && str_starts_with($a->author_key, AuthorKey::PHONE);
        $rooms = $a->rooms !== null && $a->rooms === $b->rooms;
        $district = filled($a->district_code) && $a->district_code === $b->district_code;
        $floor = $a->floor !== null && $a->floor === $b->floor;
        $areaKnown = ($a->area_m2 !== null && $b->area_m2 !== null) || ($a->land_sotka !== null && $b->land_sotka !== null);
        $samePrice = $a->price !== null && $a->price === $b->price && $a->currency === $b->currency;
        $shared = self::sharedPhotos($a, $b);
        // Channels put one banner into every post, so a few common pictures among many prove nothing.
        $photos = $shared > 0 && $shared * 2 >= min($a->photos->count(), $b->photos->count());

        // A realtor has many flats alike under one phone, so a floor or an area alone is not enough.
        if ($author && $rooms && $district
            && ($photos || ($floor && $areaKnown) || (($floor || $areaKnown) && $samePrice))) {
            $facts = ['phone', 'rooms', 'district'];
            if ($floor) {
                $facts[] = 'floor';
            }
            if ($areaKnown) {
                $facts[] = 'area';
            }
            if ($samePrice) {
                $facts[] = 'price';
            }
            if ($photos) {
                $facts[] = 'photo';
            }

            return ['rule' => 'phone', 'facts' => $facts];
        }
        // Copied photos must not let a stranger take the place, and the phone, of somebody else's listing: whoever edits an
        // old post would become its main one.
        if (! $author && ! self::sameUsername($a, $b)) {
            return null;
        }
        if (filled($a->duplicate_group) && $a->duplicate_group === $b->duplicate_group
            && $a->sourceListing->source_id === $b->sourceListing->source_id) {
            return ['rule' => 'group', 'facts' => ['source_group', $author ? 'author' : 'username']];
        }
        if ($rooms && $photos && $shared >= Config::integer('matching.shared_photos')) {
            return ['rule' => 'photos', 'facts' => ['photos', 'rooms']];
        }

        return null;
    }

    /** Two posts without a phone that name one Telegram contact. */
    private static function sameUsername(#[\SensitiveParameter] ChannelListing $a, #[\SensitiveParameter] ChannelListing $b): bool
    {
        return filled($a->contact_username) && strcasecmp($a->contact_username, (string) $b->contact_username) === 0
            && ! str_starts_with((string) $a->author_key, AuthorKey::PHONE) && ! str_starts_with((string) $b->author_key, AuthorKey::PHONE);
    }

    /** Pictures of `$a` that `$b` has too: the same file, or the same picture saved again (`PhotoFingerprint`). */
    private static function sharedPhotos(#[\SensitiveParameter] ChannelListing $a, #[\SensitiveParameter] ChannelListing $b): int
    {
        $keys = $b->photos->pluck('source_key')->flip();
        $prints = $b->photos->pluck('fingerprint')->filter()->flip();

        return $a->photos->filter(fn (ChannelListingPhoto $photo): bool => $keys->has($photo->source_key)
            || ($photo->fingerprint !== null && $prints->has($photo->fingerprint)))->count();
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
