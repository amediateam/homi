<?php

namespace App\Services\Listings\Channel;

use App\Models\ChannelListing;
use App\Models\HarvestedMedian;
use App\Services\Owner\MarketVerdict;
use App\Services\Owner\MedianBook;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Data\GeoPoint;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The channel listings of the public landing (WP-110): flats with a dollar price and a number of rooms, without a
 * takedown mark. A city may have many thousands, so the counts are grouped by the database and only the few flats the
 * page draws are read.
 *
 * @phpstan-type LandingFlat array{summary: ListingSummary, rooms: int, usd: int, delta: float|null, tone: string|null, at: CarbonImmutable, shown: GeoPoint|null, owner: bool|null}
 * @phpstan-type LandingGroup array{district: string|null, rooms: int, all: int, week: int, day: int}
 */
final readonly class ChannelLanding
{
    public function __construct(private SourceManager $sources) {}

    public function any(SearchFilters $filters): bool
    {
        return $this->flats($filters)->exists();
    }

    /** @return list<LandingGroup> */
    public function groups(SearchFilters $filters, CarbonImmutable $weekStart, CarbonImmutable $dayStart): array
    {
        $since = 'SUM(CASE WHEN posted_at >= ? THEN 1 ELSE 0 END)';
        $rows = $this->flats($filters)->toBase()->select(['district_code', 'rooms'])
            ->selectRaw("COUNT(*) AS total, {$since} AS week, {$since} AS day", [$weekStart, $dayStart])
            ->groupBy('district_code', 'rooms')->orderBy('district_code')->orderBy('rooms')->get();
        $groups = [];
        foreach ($rows as $row) {
            $groups[] = [
                'district' => $row->district_code === null ? null : (string) $row->district_code,
                'rooms' => (int) $row->rooms, 'all' => (int) $row->total, 'week' => (int) $row->week, 'day' => (int) $row->day,
            ];
        }

        return $groups;
    }

    /**
     * @param  array<int, HarvestedMedian>  $book
     * @param  list<GeoPoint>|null  $area  only flats with a point inside it
     * @return list<LandingFlat>
     */
    public function newest(SearchFilters $filters, SourceContext $context, CarbonImmutable $now, array $book, int $limit, ?array $area = null): array
    {
        $market = new ChannelMarket([$filters->city => $book]);
        $query = $this->flats($filters)->select(ChannelListingPresenter::COLUMNS)->with(ChannelListingPresenter::relations());
        if ($area !== null) {
            ChannelGeometry::within($query, $area);
        }
        $rows = $query->orderByDesc('posted_at')->orderByDesc('number')->limit($limit)->get();
        if ($rows->isEmpty()) {
            return [];
        }

        $reference = $this->sources->reference('source.reference', $context)->source->reference($context);
        $presenter = new ChannelListingPresenter($context, $reference, $market, $now);
        $flats = [];
        foreach ($rows as $row) {
            $verdict = $market->verdict($row);
            $summary = $presenter->summary($row);
            $flats[] = [
                'summary' => $summary, 'rooms' => (int) $row->rooms, 'usd' => (int) $row->price_usd,
                'delta' => $verdict['delta'] ?? null, 'tone' => $verdict['tone'] ?? null,
                'at' => $row->posted_at, 'shown' => $row->location, 'owner' => $summary->isOwner,
            ];
        }

        return $flats;
    }

    /**
     * Flats posted since `$from` whose price is below their median by `$share` or more.
     *
     * @param  array<int, HarvestedMedian>  $book
     */
    public function bargains(SearchFilters $filters, CarbonImmutable $from, array $book, float $share): int
    {
        if ($book === []) {
            return 0;
        }

        $count = 0;
        $groups = $this->flats($filters)->where('posted_at', '>=', $from)->toBase()
            ->select(['district_code', 'rooms', 'price_usd'])->selectRaw('COUNT(*) AS total')->groupBy('district_code', 'rooms', 'price_usd')->get();
        foreach ($groups as $group) {
            $median = MedianBook::pick($book, $group->district_code, (int) $group->rooms);
            if ($median !== null && MarketVerdict::for((int) $group->price_usd, $median)['delta'] <= -$share) {
                $count += (int) $group->total;
            }
        }

        return $count;
    }

    /** @return Builder<ChannelListing> */
    private function flats(SearchFilters $filters): Builder
    {
        return (new ChannelSearch(new ChannelMarket, CarbonImmutable::now()))->matching($filters)
            ->whereNotNull('price_usd')->whereNotNull('rooms')
            ->whereNotExists(fn (QueryBuilder $marks) => $marks->selectRaw('1')->from('listing_marks')
                ->whereColumn('listing_marks.listing_number', 'channel_listings.number')->whereNotNull('listing_marks.taken_down_at'));
    }
}
