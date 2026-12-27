<?php

namespace App\Services\Listings\Native;

use App\Enums\Deal;
use App\Enums\ListingSort;
use App\Enums\OwnerListingStatus;
use App\Exceptions\Sources\SourceNotFound;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\HarvestedMedian;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Services\Listings\FeedSortKey;
use App\Services\Owner\MedianBook;
use App\Services\Owner\OwnerStats;
use App\Services\Owner\PublicPhotoWriter;
use App\Services\Requests\ResponseTime;
use App\Services\Search\ListingQuery;
use App\Services\Search\SearchCities;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\Data\MapPoint;
use App\Services\Sources\Data\MapPoints;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The owner listings shared by the native driver, the mixed feed and the public landing (WP-86, WP-100, WP-101).
 * Only the landing caches its public answers across users.
 *
 * - Candidates of a search: one query — `active`, neither held, withdrawn nor purged, with a number, in the search's
 *   cities (`SearchCities`) — then `NativeListingFilter::matches()` on every row. At most `owner.merge.native_cap` rows
 *   are read, the newest kept; above that one warning is logged an hour and the day counter
 *   `listings:native:capped:<Y-m-d>` (kept two days, as WP-42's legacy counters) counts it (RK-36). A search of another
 *   deal than long-term rent reads nothing (the cabinet has rent only).
 * - The search count, the new-since count, the flow's week and the map points use the candidates. `GET /cities` counts
 *   all listed rentals in one grouped query, without the search's row cap.
 * - A card, a preview and previews by number: `active` → the card of the presenter; `paused`, `rented` or `removed` →
 *   its unlisted card; held, withdrawn, purged, never published or an unknown number → `SourceNotFound`, one answer for
 *   all, so a walk of the numbers tells nothing (`OwnerListing::known()`).
 * - While `owner.public` is off (`OWNER_LISTINGS_PUBLIC=false`) there are no candidates and every number is not found.
 *
 * It never reads the true point or the owner's number: `NativeRow::COLUMNS` selects neither.
 *
 * @phpstan-type LandingItems array<int, array{row: NativeRow, summary: ListingSummary}>
 */
final class NativeListingSource
{
    public const int FLOW_DAYS = 7;

    public function __construct(
        private readonly SourceManager $sources,
        private readonly NativeListingPresenter $presenter,
        private readonly ResponseTime $responses,
    ) {}

    /** Whether native listings are public at all (`owner.public`). */
    public static function public(): bool
    {
        return Config::boolean('owner.public');
    }

    /**
     * Whether a native number is in the feed now: public, `active`, neither held, withdrawn nor purged (one indexed
     * query). WP-46's delivery check asks it, so a radar item planned before a pause, a hold or the switch-off does not
     * leave.
     */
    public static function isListed(int $number): bool
    {
        return self::public() && self::listedQuery()->where('number', $number)->exists();
    }

    /** @return array<string, int> listed rentals by their own city, before regions include the cities they cover */
    public static function countsByCity(): array
    {
        if (! self::public()) {
            return [];
        }

        /** @var array<string, int|string> $counts */
        $counts = self::listedQuery()->whereNotNull('city')
            ->selectRaw('city, count(*) as total')->groupBy('city')
            ->toBase()->pluck('total', 'city')->all();

        return array_map(intval(...), $counts);
    }

    /**
     * The matching listings as previews, in the order of the sort (`FeedSortKey::precedes()`).
     *
     * @return list<ListingSummary>
     *
     * @throws SourceUnavailable when the reference data cannot be read
     */
    public function feedItems(SearchFilters $filters, ListingSort $sort, SourceContext $context, ?CarbonImmutable $now = null): array
    {
        return array_column($this->candidates(new ListingQuery($filters, $sort), $context, [], $now ?? CarbonImmutable::now()), 'item');
    }

    /**
     * The landing needs the unrounded verdict alongside the localised preview, newest first. The map also
     * shows district medians for which this search has no flat, so it takes the whole city's book.
     *
     * @return array{items: LandingItems, medians: array<int, HarvestedMedian>}
     */
    public function landingRows(SearchFilters $filters, SourceContext $context, CarbonImmutable $now, bool $photos): array
    {
        $medians = MedianBook::forCity($filters->city);
        $rows = $this->rows($filters, $now, $photos, [$filters->city => $medians]);
        $views = $this->views($rows, $context, $now);
        $items = [];

        foreach ($rows as $row) {
            if ($row->priceUsd !== null && $row->rooms !== null && $row->publishedAt !== null) {
                $items[$row->number] = ['row' => $row, 'summary' => $this->presenter->summary($row, $views[$row->city ?? ''])];
            }
        }

        return ['items' => $items, 'medians' => $medians];
    }

    /**
     * The sorted candidates after the cursor's native position, each with its sort key.
     *
     * @param  array{0: float|null, 1: int}|array{}  $after
     * @return list<array{item: ListingSummary, key: float|null}>
     *
     * @throws SourceUnavailable when the reference data cannot be read
     */
    public function candidates(ListingQuery $query, SourceContext $context, array $after, CarbonImmutable $now): array
    {
        $sort = $query->sort;
        $rows = $this->rows($query->filters, $now, photos: true);
        $views = $this->views($rows, $context, $now);
        $keyed = [];

        foreach ($rows as $row) {
            $item = $this->presenter->summary($row, $views[$row->city ?? '']);
            $key = FeedSortKey::of($sort, $item, $now);

            if ($after === [] || FeedSortKey::precedes($sort, $after[0], $after[1], $key, $item->number)) {
                $keyed[] = ['item' => $item, 'key' => $key];
            }
        }

        usort($keyed, fn (array $a, array $b): int => FeedSortKey::precedes($sort, $a['key'], $a['item']->number, $b['key'], $b['item']->number) ? -1 : 1);

        return $keyed;
    }

    public function count(SearchFilters $filters): int
    {
        return count($this->rows($filters, CarbonImmutable::now()));
    }

    /** The matching listings published after `$since` (Unix seconds). */
    public function newSince(SearchFilters $filters, int $since): int
    {
        return count(array_filter($this->rows($filters, CarbonImmutable::now()), fn (NativeRow $row): bool => $row->publishedAt !== null && $row->publishedAt->getTimestamp() > $since));
    }

    /** The matching listings published in the last 7 days (the flow's `week`). */
    public function week(SearchFilters $filters): int
    {
        $from = CarbonImmutable::now()->subDays(self::FLOW_DAYS);

        return count(array_filter($this->rows($filters, CarbonImmutable::now()), fn (NativeRow $row): bool => $row->publishedAt !== null && $row->publishedAt->greaterThanOrEqualTo($from)));
    }

    /**
     * The pins the mixed map adds to both its counts.
     *
     * @return list<MapPoint>
     *
     * @throws SourceUnavailable when the reference data cannot be read
     */
    public function points(SearchFilters $filters, SourceContext $context): array
    {
        return $this->map($filters, $context)->points;
    }

    /**
     * Every match counts toward the total. Only listings with a shown point have a pin.
     *
     * @throws SourceUnavailable when the reference data cannot be read
     */
    public function map(SearchFilters $filters, SourceContext $context): MapPoints
    {
        return $this->timedMap($filters, $context)['map'];
    }

    /**
     * Keep publication times beside the pins so the native driver can merge them before cutting the map.
     *
     * @return array{map: MapPoints, times: array<int, int|null>}
     */
    public function timedMap(SearchFilters $filters, SourceContext $context): array
    {
        $now = CarbonImmutable::now();
        $rows = $this->rows($filters, $now);
        $views = $this->views($rows, $context, $now);
        $points = [];
        $times = [];

        foreach ($rows as $row) {
            $point = $this->presenter->point($row, $views[$row->city ?? '']);

            if ($point !== null) {
                $points[] = $point;
                $times[$point->number] = $row->publishedAt?->getTimestamp();
            }
        }

        return ['map' => new MapPoints($points, count($rows), count($points)), 'times' => $times];
    }

    /** @throws SourceNotFound|SourceUnavailable */
    public function details(int $number, SourceContext $context): ListingDetails
    {
        $listing = $this->carded([$number])[$number] ?? throw new SourceNotFound('Listing not found.');
        $row = $this->row($listing, $listing->city === null ? null : MedianBook::for($listing->city, $listing->district_code, $listing->room ? 1 : (int) $listing->rooms));
        $extras = $listing->listed() ? new NativeCardExtras(
            views: OwnerStats::views($listing),
            authorCount: self::listedQuery()->where('user_id', $listing->user_id)->count(),
            responseMinutes: $this->responses->forOwnerId($listing->user_id),
        ) : new NativeCardExtras(0, 0, null);

        return $this->presenter->details($row, $this->view($context, $listing->city, CarbonImmutable::now()), $extras);
    }

    /** Request notices use persisted listing details even after a listing leaves the public feed. */
    public function noticeSummary(OwnerListing $listing, SourceContext $context): ListingSummary
    {
        $now = CarbonImmutable::now();
        try {
            $view = $this->view($context, $listing->city, $now);
        } catch (Throwable) {
            Log::warning('bot.notice.summary_fallback', ['count' => 1]);
            $view = new NativeView($context->locale, $context->currency, 0.0, null, $now);
        }

        return $this->presenter->summary(NativeRow::from($listing, [], null), $view);
    }

    /** @throws SourceNotFound|SourceUnavailable */
    public function preview(int $number, SourceContext $context): ListingSummary
    {
        return $this->previews([$number], $context)[$number] ?? throw new SourceNotFound('Listing not found.');
    }

    /**
     * @param  list<int>  $numbers
     * @return array<int, ListingSummary> keyed by number; numbers without a card are absent
     *
     * @throws SourceUnavailable when the reference data cannot be read
     */
    public function previews(array $numbers, SourceContext $context): array
    {
        $now = CarbonImmutable::now();
        $previews = [];
        $views = [];
        $medians = [];

        foreach ($this->carded($numbers) as $number => $listing) {
            $city = $listing->city ?? '';
            $medians[$city] ??= $city === '' ? [] : MedianBook::forCity($city);
            $views[$city] ??= $this->view($context, $listing->city, $now);
            $row = $this->row($listing, MedianBook::pick($medians[$city], $listing->district_code, $listing->room ? 1 : (int) $listing->rooms));
            $previews[$number] = $this->presenter->summary($row, $views[$city]);
        }

        return $previews;
    }

    /**
     * The matching rows of a search, newest first.
     *
     * @param  array<string, array<int, HarvestedMedian>>  $medians  books already read, by city
     * @return list<NativeRow>
     */
    private function rows(SearchFilters $filters, CarbonImmutable $now, bool $photos = false, array $medians = []): array
    {
        if (! self::public() || $filters->deal !== Deal::RentLong) {
            return [];
        }

        $cap = max(1, Config::integer('owner.merge.native_cap'));
        $query = self::listedQuery()->select(NativeRow::COLUMNS)->whereIn('city', SearchCities::of($filters))
            ->orderByDesc('published_at')->orderByDesc('number')->limit($cap + 1);
        $listings = ($photos ? $query->with('photos') : $query)->get();

        if ($listings->count() > $cap) {
            $listings = $listings->take($cap);
            $this->capped($filters->city, $cap);
        }

        $rows = [];

        foreach ($listings as $listing) {
            $city = $listing->city ?? '';
            $medians[$city] ??= MedianBook::forCity($city);
            $row = $this->row($listing, MedianBook::pick($medians[$city], $listing->district_code, $listing->room ? 1 : (int) $listing->rooms), $photos);

            if (NativeListingFilter::matches($filters, $row, $now)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** @return Builder<OwnerListing> the listings in the feed */
    private static function listedQuery(): Builder
    {
        return OwnerListing::query()->where('status', OwnerListingStatus::Active->value)->whereNotNull('number')
            ->whereNull('held_at')->whereNull('withdrawn_at')->whereNull('purged_at');
    }

    /**
     * The listings of the numbers that answer a card (`OwnerListing::whereKnown()`), keyed by number. The numbers are
     * sequential, so a held, withdrawn, purged or never published one must not differ from an unknown one.
     *
     * @param  list<int>  $numbers
     * @return array<int, OwnerListing>
     */
    private function carded(array $numbers): array
    {
        if (! self::public() || $numbers === []) {
            return [];
        }

        $listings = [];

        foreach (array_chunk(array_values(array_unique($numbers)), 500) as $chunk) {
            $found = OwnerListing::query()->select(NativeRow::COLUMNS)->with('photos')->whereKnown()->whereIn('number', $chunk)->get();

            foreach ($found as $listing) {
                $listings[(int) $listing->number] = $listing;
            }
        }

        return $listings;
    }

    private function row(OwnerListing $listing, ?HarvestedMedian $median, bool $photos = true): NativeRow
    {
        return NativeRow::from($listing, $photos ? self::photos($listing) : [], $median);
    }

    /**
     * The public copies' addresses while they show the listing's current photos (WP-84, as `OwnerListingView` names
     * them); none otherwise.
     *
     * @return list<string>
     */
    private static function photos(OwnerListing $listing): array
    {
        $token = $listing->photo_token;

        if ($token === null || ! $listing->showsPhotos() || $listing->photo_set !== PublicPhotoWriter::signature($listing->photos)) {
            return [];
        }

        return array_values($listing->photos->map(fn (OwnerListingPhoto $photo): string => PublicPhotoWriter::url($token, $photo))->all());
    }

    /**
     * The view of each row's own city: a search of a region can hold the listings of a city inside it.
     *
     * @param  list<NativeRow>  $rows
     * @return array<string, NativeView>
     *
     * @throws SourceUnavailable
     */
    private function views(array $rows, SourceContext $context, CarbonImmutable $now): array
    {
        $views = [];

        foreach ($rows as $row) {
            $views[$row->city ?? ''] ??= $this->view($context, $row->city, $now);
        }

        return $views;
    }

    /** @throws SourceUnavailable */
    private function view(SourceContext $context, ?string $city, CarbonImmutable $now): NativeView
    {
        $reference = $this->sources->reference('source.reference', $context)->source->reference($context);
        $found = null;

        foreach ($reference->cities as $known) {
            if ($known->code === $city) {
                $found = $known;
            }
        }

        return new NativeView($context->locale, $context->currency, $reference->usdUzs, $found, $now);
    }

    /** One warning an hour and the day's counter when a search's cities hold more native rows than the cap. */
    private function capped(string $city, int $cap): void
    {
        $key = 'listings:native:capped:'.now()->format('Y-m-d');
        Cache::add($key, 0, 2 * 86_400);
        Cache::increment($key);

        if (Cache::add('listings:native:capped:once', 1, 3600)) {
            Log::warning('The native listings of a city exceed the mixed feed\'s cap; the newest are kept.', ['city' => $city, 'cap' => $cap]);
        }
    }
}
