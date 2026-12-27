<?php

namespace App\Services\Listings\Channel;

use App\Enums\Deal;
use App\Enums\ListingSort;
use App\Enums\OwnerFilter;
use App\Enums\PropertyType;
use App\Models\ChannelListing;
use App\Services\Listings\FeedSortKey;
use App\Services\Listings\Native\NativeListingFilter;
use App\Services\Search\ListingQuery;
use App\Services\Search\SearchCities;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Data\ReferenceData;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

final readonly class ChannelSearch
{
    private const int MARKET_CAP = 5000;

    /** `price_usd` is a four-byte integer, and PostgreSQL refuses to compare it with more. */
    private const int MAX_PRICE = 2_147_483_647;

    public function __construct(private ChannelMarket $market, private CarbonImmutable $now) {}

    /** @return Builder<ChannelListing> */
    public static function listed(): Builder
    {
        return ChannelListing::query()->whereListed()->whereNull('purged_at');
    }

    /** @return Builder<ChannelListing> */
    public function matching(SearchFilters $filters): Builder
    {
        $query = $this->filtered($filters);

        if ($filters->belowMedian) {
            $numbers = $this->marketNumbers($query, $filters, false, []);
            $query->whereIntegerInRaw('number', $numbers);
        }

        return $query;
    }

    /**
     * @param  array{0: float|null, 1: int}|array{}  $after
     * @return Collection<int, ChannelListing>
     */
    public function page(ListingQuery $request, ReferenceData $reference, array $after): Collection
    {
        $sort = $request->sort;
        $limit = max(1, $request->limit) + 1;
        $query = $sort === ListingSort::Deal ? $this->filtered($request->filters) : $this->matching($request->filters);

        if ($sort === ListingSort::Deal) {
            // The driver orders these candidates together with the owner listings.
            $numbers = array_slice($this->marketNumbers($query, $request->filters, true, $after), 0, $limit);
            $query->whereIntegerInRaw('number', $numbers);
        }

        $columns = ChannelListingPresenter::COLUMNS;
        $query->select($columns);
        ChannelGeometry::distance($query, $reference);

        if ($sort === ListingSort::Cheap || $sort === ListingSort::Expensive) {
            return $this->pricePage($query, $sort, $after, $limit);
        }

        if ($sort === ListingSort::New) {
            // posted_at has second precision. Keep the indexed pair intact.
            if ($after !== []) {
                // A client-supplied timestamp must fit the four-digit year of posted.at.
                if ($after[0] === null || $after[0] < -62_135_596_800 || $after[0] > 253_402_300_799) {
                    return new Collection;
                }
                $query->whereRaw('(posted_at, number) < (?, ?)', [CarbonImmutable::createFromTimestampUTC((int) $after[0]), $after[1]]);
            }
            $query->orderByDesc('posted_at');
        } elseif ($sort === ListingSort::Center) {
            if ($after !== []) {
                // Filter on the same rounded distance the card shows.
                $query = ChannelListing::query()->fromSub($query, 'distances')->select([...$columns, 'center_km']);
                [$key, $number] = $after;
                if ($key === null) {
                    $query->whereNull('center_km')->where('number', '<', $number);
                } else {
                    $query->where(function (Builder $position) use ($key, $number): void {
                        $position->where('center_km', '>', $key)
                            ->orWhere(fn (Builder $tie) => $tie->where('center_km', $key)->where('number', '<', $number))
                            ->orWhereNull('center_km');
                    });
                }
            }
            $query->orderByRaw('center_km ASC NULLS LAST');
        } elseif ($sort === ListingSort::Ppm && $after !== [] && $after[0] === null) {
            $query->where('number', '<', $after[1]);
        }

        return $query->orderByDesc('number')->limit($limit)->get();
    }

    /**
     * A backward scan of the price index starts with NULLs. Read the priced range first in either
     * direction, then fill only the remaining places from the NULL range in descending number order.
     *
     * @param  Builder<ChannelListing>  $query
     * @param  array{0: float|null, 1: int}|array{}  $after
     * @return Collection<int, ChannelListing>
     */
    private function pricePage(Builder $query, ListingSort $sort, array $after, int $limit): Collection
    {
        $unpriced = (clone $query)->whereNull('price_usd')->orderByDesc('number');
        if ($after !== [] && $after[0] === null) {
            return $unpriced->where('number', '<', $after[1])->limit($limit)->get();
        }

        $cheap = $sort === ListingSort::Cheap;
        $query->whereNotNull('price_usd');
        if ($after !== []) {
            [$key, $number] = $after;
            if ($key != (int) $key || abs($key) > self::MAX_PRICE) {
                return new Collection;
            }
            $key = (int) $key;
            $query->where('price_usd', $cheap ? '>=' : '<=', $key)
                ->where(fn (Builder $tie) => $tie->where('price_usd', '<>', $key)->orWhere('number', '<', $number));
        }
        $rows = $query->orderBy('price_usd', $cheap ? 'asc' : 'desc')->orderByDesc('number')->limit($limit)->get();
        if ($rows->count() < $limit) {
            foreach ($unpriced->limit($limit - $rows->count())->get() as $row) {
                $rows->push($row);
            }
        }

        return $rows;
    }

    private static function price(?int $price): ?int
    {
        return $price === null ? null : min($price, self::MAX_PRICE);
    }

    /** @return Builder<ChannelListing> */
    private function filtered(SearchFilters $filters): Builder
    {
        $query = self::listed()->whereIn('city', SearchCities::of($filters))->where('deal', $filters->deal->value)
            ->whereIn('type', array_map(fn (PropertyType $type): string => $type->value, $filters->types));

        if ($filters->zones !== [] || $filters->nearMetro || $filters->appliances !== [] || $filters->tenant !== null || $filters->market !== null) {
            return $query->whereRaw('1 = 0');
        }

        if ($filters->owner === OwnerFilter::Owners) {
            $query->where('author_role', 'owner');
        } elseif ($filters->owner === OwnerFilter::NoAgents) {
            $query->whereNotIn('author_role', ['agent', 'agency']);
        }
        if ($filters->districts !== []) {
            $query->whereIn('district_code', $filters->districts);
        }
        if ($filters->roomsMin !== null) {
            $query->whereRaw("CASE WHEN type = 'room' THEN 1 ELSE rooms END >= ?", [$filters->roomsMin]);
        }
        if ($filters->roomsMax !== null && $filters->roomsMax < 4) {
            $query->whereRaw("CASE WHEN type = 'room' THEN 1 ELSE rooms END <= ?", [$filters->roomsMax]);
        }
        foreach (['price_usd' => [self::price($filters->priceMin), self::price($filters->priceMax)], 'area_m2' => [$filters->areaMin, $filters->areaMax]] as $column => [$min, $max]) {
            if ($min !== null) {
                $query->where($column, '>=', $min);
            }
            if ($max !== null) {
                $query->where($column, '<=', $max);
            }
        }
        if ($filters->furnished !== null) {
            $query->where('furniture', $filters->furnished);
        }
        if ($filters->renovation !== []) {
            // Sales have their own directory, including shell, outside the long-rent map.
            $codes = $filters->deal !== Deal::RentLong ? $filters->renovation : array_filter(
                array_keys(Config::array('owner.renovation_map')),
                fn (string $code): bool => array_intersect(NativeListingFilter::renovations($code), $filters->renovation) !== [],
            );
            $query->whereIn('renovation', $codes);
        }
        if ($filters->floorNotFirst) {
            $query->where('floor', '>', 1);
        }
        if ($filters->floorNotLast) {
            $query->whereColumn('floor', '<>', 'floors_total');
        }
        if ($filters->pets || $filters->petsOnly) {
            $query->where('pets', true);
        }
        if ($filters->postedDays !== null) {
            $query->where('posted_at', '>=', $this->now->subDays($filters->postedDays));
        }
        if ($filters->polygon !== null) {
            ChannelGeometry::within($query, $filters->polygon);
        }

        return $query;
    }

    /**
     * Only the median needs a PHP pass. Cut before applying the cursor so every page uses the same pool.
     *
     * @param  Builder<ChannelListing>  $query
     * @param  array{0: float|null, 1: int}|array{}  $after
     * @return list<int>
     */
    private function marketNumbers(Builder $query, SearchFilters $filters, bool $sort, array $after): array
    {
        $rows = (clone $query)->select(['number', 'deal', 'type', 'city', 'district_code', 'rooms', 'price_usd'])
            ->orderByDesc('posted_at')->orderByDesc('number')->limit(self::MARKET_CAP + 1)->get();
        if ($rows->count() > self::MARKET_CAP && Cache::add('listings:channel:capped:once', 1, 3600)) {
            Log::warning('Channel median search kept only the newest listings.', ['city' => $filters->city, 'cap' => self::MARKET_CAP]);
        }

        $keys = [];
        foreach ($rows->take(self::MARKET_CAP) as $row) {
            $delta = $this->market->verdict($row)['delta'] ?? null;
            if ($filters->belowMedian && ($delta === null || $delta >= 0)) {
                continue;
            }
            $key = $delta === null ? null : round($delta, 4);
            if ($after === [] || FeedSortKey::precedes(ListingSort::Deal, $after[0], $after[1], $key, $row->number)) {
                $keys[$row->number] = $key;
            }
        }

        $numbers = array_keys($keys);
        if ($sort) {
            usort($numbers, fn (int $a, int $b): int => FeedSortKey::precedes(ListingSort::Deal, $keys[$a], $a, $keys[$b], $b) ? -1 : 1);
        }

        return $numbers;
    }
}
