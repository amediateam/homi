<?php

namespace App\Services\Search;

use Illuminate\Support\Facades\Config;

/**
 * The cities whose listings a search takes (WP-99, DEC-156). A listing has one city, the smallest one around its point,
 * so the listings of a city that is an entry of its own inside a region would be missing from a search of the whole
 * region; `filters.city_covers` names those cities. A search that names districts or zones means only them: their codes
 * belong to the city it names. Every source HOMI filters itself asks here, and so does the owner's demand.
 */
final class SearchCities
{
    /** @return non-empty-list<string> the search's own city first */
    public static function of(SearchFilters $filters): array
    {
        $covered = $filters->districts === [] && $filters->zones === [] ? self::covers()[$filters->city] ?? [] : [];

        return [$filters->city, ...$covered];
    }

    /**
     * The other way round: the cities a search can name to take a listing of `$city`.
     *
     * @return non-empty-list<string> the listing's own city first
     */
    public static function reaching(string $city): array
    {
        return [$city, ...self::coveringRegions($city)];
    }

    /** @return list<string> the regions whose searches already count this city */
    public static function coveringRegions(string $city): array
    {
        return array_keys(array_filter(self::covers(), fn (array $covered): bool => in_array($city, $covered, true)));
    }

    /** @return array<string, list<string>> */
    private static function covers(): array
    {
        /** @var array<string, list<string>> $covers */
        $covers = Config::array('filters.city_covers');

        return $covers;
    }
}
