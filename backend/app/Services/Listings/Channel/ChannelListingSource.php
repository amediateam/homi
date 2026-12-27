<?php

namespace App\Services\Listings\Channel;

use App\Exceptions\Listings\ContactUnavailable;
use App\Exceptions\Sources\SourceNotFound;
use App\Models\ChannelListing;
use App\Services\Listings\FeedSortKey;
use App\Services\Listings\TakedownListingSource;
use App\Services\Personal\AuthorLabel;
use App\Services\Search\ListingQuery;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Data\ListingContact;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\Data\MapPoints;
use App\Services\Sources\Legacy\LegacyContact;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final readonly class ChannelListingSource
{
    public const int MAP_LIMIT = 5000;

    public function __construct(private SourceManager $sources) {}

    /**
     * @param  array{0: float|null, 1: int}|array{}  $after
     * @return list<array{item: ListingSummary, key: float|null}>
     */
    public function candidates(ListingQuery $query, SourceContext $context, array $after, CarbonImmutable $now): array
    {
        $presenter = $this->presenter($context, $now);
        $search = new ChannelSearch($presenter->market, $now);
        $rows = $search->page($query, $presenter->reference, $after)->load(ChannelListingPresenter::relations());
        $items = [];
        foreach ($rows as $row) {
            $item = $presenter->summary($row);
            $items[] = ['item' => $item, 'key' => FeedSortKey::of($query->sort, $item, $now)];
        }

        return $items;
    }

    public function count(SearchFilters $filters, ?CarbonImmutable $from = null): int
    {
        $query = (new ChannelSearch(new ChannelMarket, CarbonImmutable::now()))->matching($filters);
        if ($from !== null) {
            $query->where('posted_at', '>=', $from);
        }

        return $query->count();
    }

    /** @return array<string, array<string, int>> Listed rows by city and deal before adding covered cities. */
    public static function countsByCity(): array
    {
        $counts = [];
        $groups = ChannelSearch::listed()->selectRaw('city, deal, count(*) as total')->groupBy('city', 'deal')->toBase()->get();
        foreach ($groups as $group) {
            $counts[$group->city][$group->deal] = (int) $group->total;
        }

        return $counts;
    }

    /** @return array{map: MapPoints, times: array<int, int>} */
    public function timedMap(SearchFilters $filters, SourceContext $context): array
    {
        $now = CarbonImmutable::now();
        $market = new ChannelMarket;
        $query = (new ChannelSearch($market, $now))->matching($filters);
        $counts = (clone $query)->toBase()->selectRaw('count(*) as total, count(location) as pins')->first();
        $total = (int) ($counts->total ?? 0);
        $pins = (int) ($counts->pins ?? 0);
        if ($pins === 0) {
            return ['map' => new MapPoints([], $total, 0), 'times' => []];
        }

        $rows = $query->select(['number', 'city', 'deal', 'type', 'district_code', 'rooms', 'location', 'posted_at', 'price', 'price_usd', 'currency'])
            ->whereNotNull('location')->orderByDesc('posted_at')->orderByDesc('number')->limit(self::MAP_LIMIT)->get();
        $presenter = $this->presenter($context, $now, $market);
        $points = [];
        $times = [];
        foreach ($rows as $row) {
            $points[] = $presenter->point($row);
            $times[$row->number] = $row->posted_at->getTimestamp();
        }

        // An arrival between the aggregate and the page must not make the totals smaller than the page.
        return ['map' => new MapPoints($points, max($total, count($points)), max($pins, count($points))), 'times' => $times];
    }

    public function details(int $number, SourceContext $context): ListingDetails
    {
        $targets = $this->resolve([$number]);
        if ($targets === []) {
            throw new SourceNotFound('Listing not found.');
        }
        $presenter = $this->presenter($context, CarbonImmutable::now());
        $listing = $this->cards($targets, $presenter, true)[$number] ?? throw new SourceNotFound('Listing not found.');

        return $presenter->details($listing);
    }

    /**
     * @param  list<int>  $numbers
     * @return array<int, ListingSummary>
     */
    public function previews(array $numbers, SourceContext $context): array
    {
        $targets = $numbers === [] ? [] : $this->resolve($numbers);
        if ($targets === []) {
            return [];
        }
        $presenter = $this->presenter($context, CarbonImmutable::now());

        return array_map($presenter->summary(...), $this->cards($targets, $presenter, false));
    }

    public function hasContact(int $number): bool
    {
        $listing = $this->contactQuery($number)->select(['status', 'merged_into_id'])->selectRaw('phone IS NOT NULL AS has_phone')->first()
            ?? throw new SourceNotFound('Listing not found.');

        return $listing->listed() && (bool) $listing->getAttribute('has_phone');
    }

    public function authorPhoneLabel(int $number): ?string
    {
        try {
            return AuthorLabel::ofPhone($this->contact($number)->phone);
        } catch (ContactUnavailable) {
            return null;
        }
    }

    public function contact(int $number): ListingContact
    {
        $listing = $this->contactQuery($number)->whereListed()->select(['phone'])->first();
        $phone = $listing->phone ?? throw new ContactUnavailable;

        return new ListingContact('', '', $phone, LegacyContact::format($phone));
    }

    /** @return Builder<ChannelListing> */
    private function contactQuery(int $number): Builder
    {
        $target = $this->resolve([$number])[$number] ?? throw new SourceNotFound('Listing not found.');
        if ($target !== $number) {
            TakedownListingSource::requireVisible($target);
        }

        return ChannelListing::query()->where('number', $target)->whereNull('purged_at');
    }

    /**
     * @param  array<int, int>  $targets
     * @return array<int, ChannelListing>
     */
    private function cards(array $targets, ChannelListingPresenter $presenter, bool $details): array
    {
        $query = ChannelListing::query()->select(ChannelListingPresenter::COLUMNS)->whereNull('purged_at')->whereNull('merged_into_id')
            ->whereIntegerInRaw('number', array_values($targets))->with(ChannelListingPresenter::relations());
        ChannelGeometry::distance($query, $presenter->reference);
        if ($details) {
            $query->addSelect(['renovation', 'furniture', 'contact_username', 'price_history'])
                ->selectRaw("CASE WHEN status = 'active' THEN text END AS text, phone IS NOT NULL AS has_phone");
        }

        $rows = $query->get()->keyBy('number');
        $cards = [];
        foreach ($targets as $asked => $target) {
            if (isset($rows[$target])) {
                $cards[$asked] = $rows[$target];
            }
        }

        return $cards;
    }

    /**
     * Follow merges in batches. Missing, purged and cyclic chains have no card.
     *
     * @param  list<int>  $numbers
     * @return array<int, int> requested number to surviving number
     */
    private function resolve(array $numbers): array
    {
        $query = ChannelListing::query()->select(['id', 'number', 'merged_into_id'])->whereNull('purged_at');
        $batch = (clone $query)->whereIntegerInRaw('number', $numbers)->get();
        $roots = [];
        $rows = [];
        while ($batch->isNotEmpty()) {
            $next = [];
            foreach ($batch as $row) {
                $rows[$row->id] = $row;
                $roots[$row->number] = $row->id;
                if ($row->merged_into_id !== null) {
                    $next[$row->merged_into_id] = true;
                }
            }
            $ids = array_keys(array_diff_key($next, $rows));
            if ($ids === []) {
                break;
            }
            $batch = (clone $query)->whereKey($ids)->get();
        }

        $resolved = [];
        foreach ($numbers as $number) {
            $id = $roots[$number] ?? null;
            $seen = [];
            while ($id !== null && isset($rows[$id]) && ! isset($seen[$id])) {
                $seen[$id] = true;
                $row = $rows[$id];
                $id = $row->merged_into_id;
                if ($id === null) {
                    $resolved[$number] = $row->number;
                }
            }
        }

        return $resolved;
    }

    private function presenter(SourceContext $context, CarbonImmutable $now, ?ChannelMarket $market = null): ChannelListingPresenter
    {
        $reference = $this->sources->reference('source.reference', $context)->source->reference($context);

        return new ChannelListingPresenter($context, $reference, $market ?? new ChannelMarket, $now);
    }
}
