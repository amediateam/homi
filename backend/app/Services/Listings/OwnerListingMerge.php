<?php

namespace App\Services\Listings;

use App\Enums\ListingSort;
use App\Enums\SourceDriver;
use App\Exceptions\Listings\ContactUnavailable;
use App\Exceptions\Sources\SourceNotFound;
use App\Services\Listings\Native\NativeListingSource;
use App\Services\Search\ListingQuery;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Contracts\ListingSource;
use App\Services\Sources\Data\FlowEstimate;
use App\Services\Sources\Data\ListingContact;
use App\Services\Sources\Data\ListingDetails;
use App\Services\Sources\Data\ListingPage;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\Data\ListingTranslation;
use App\Services\Sources\Data\MapPoints;
use App\Services\Sources\Legacy\LegacyFeedCursor;
use App\Services\Sources\Legacy\LegacyFeedSlice;
use App\Services\Sources\Legacy\LegacyListingSource;
use App\Services\Sources\ResolvedSource;
use App\Services\Sources\SourceContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * The listings read from legacy and the listings HOMI's owners placed, as one source (WP-86, DEC-70): the decorator
 * `SourceManager::listings()` puts around the `legacy` driver, so every reader through `SourceManager` — the
 * controllers, the radar poller, the bot, the share service, the personal-list previews — gets both kinds. The `stub`
 * driver is never wrapped: its catalogue has its own native entries, and real native rows never reach a demo page
 * (RK-27).
 *
 * - The routing reads only `ListingNumber::isNative()`: a native number never goes to legacy, a legacy number is never
 *   looked up in HOMI's tables. `contact()` of a native number is `ContactUnavailable` — the one disclosure of a native
 *   number is WP-85's branch of `ContactService::disclose()` — and `hasContact()` / `authorPhoneLabel()` answer
 *   `false` / `null` (a masked number would still show two of the owner's digits); `translation()` is `SourceNotFound`
 *   (no original text).
 * - `count()` and `newSince()` are legacy's plus the native count; `flow()` adds the native week to `week`, `days`
 *   and `options` stay legacy's; `map()` appends the native points and adds them to `total` and `with_point`.
 * - `feed()` merges the two sorted streams by `FeedSortKey` (below); its cursor is `MergeCursor` (`m1.`).
 * - While `owner.public` is off the native part is empty everywhere and every native number is not found.
 *
 * The feed: page one with no native candidate is legacy's own page and cursor, so a search without owner listings
 * answers exactly as before this package; an `l1.` cursor continues the legacy stream alone. Otherwise one page reads
 * `LegacyListingSource::feedSlice()` from the cursor's legacy state and the native candidates after its native
 * position, and takes at most `limit` items: the head of the legacy slice goes first when it precedes the native head
 * (`FeedSortKey::precedes()`: an item without a key comes last), or, in the order by `new` only, when it has no key (a
 * legacy item with neither `posted.at` nor a `when` HOMI reads sorts as newer than every native item, so it keeps its
 * legacy place), else the native head. A native item is taken only while the slice still has an item to compare it with, or once the
 * legacy stream has ended, so a page may be shorter than `limit`. The cursor resumes legacy after the last legacy item
 * taken (or after the slice when every item of it was taken) and the natives after the last one taken; `l1.` once the
 * natives have run out, `null` once both have. A native listing published between two pages shows only if its place is
 * still ahead of the cursor, as a new legacy listing does. The caller's overlay runs after the merge, in the
 * controllers, on both kinds.
 */
final readonly class OwnerListingMerge implements ListingSource
{
    public function __construct(
        private LegacyListingSource $legacy,
        private NativeListingSource $native,
    ) {}

    /**
     * `meta.source` of a per-number answer: `native` for a native number through the merge, else the resolved driver
     * (a native stub number on the `stub` driver answers `stub`).
     *
     * @param  ResolvedSource<ListingSource>  $resolved
     */
    public static function driverFor(ResolvedSource $resolved, int $number): SourceDriver
    {
        $source = $resolved->source;
        $merged = $source instanceof self || ($source instanceof TakedownListingSource && $source->mergesOwnerListings());

        return $merged && ListingNumber::isNative($number) ? SourceDriver::Native : $resolved->driver;
    }

    public function feed(ListingQuery $query, SourceContext $context): ListingPage
    {
        $now = CarbonImmutable::now();
        $sort = $query->sort;

        if ($query->cursor === null) {
            $legacyAt = new LegacyFeedCursor(null, 0);
            $nativeAt = [];
        } elseif (str_starts_with($query->cursor, LegacyFeedCursor::PREFIX)) {
            return $this->legacy->feed($query, $context);
        } else {
            $cursor = MergeCursor::decode($query->cursor);

            if ($cursor === null || $cursor->sort !== $sort) {
                return new ListingPage([], null);
            }

            $legacyAt = $cursor->legacy;
            $nativeAt = $cursor->native;
        }

        $natives = $nativeAt === null ? [] : $this->natives($query, $context, $nativeAt, $now);

        if ($query->cursor === null && $natives === []) {
            return $this->legacy->feed($query, $context);
        }

        $slice = $legacyAt === null ? new LegacyFeedSlice([], [], null) : $this->legacy->feedSlice($query, $legacyAt, $context);
        $limit = max(1, $query->limit);
        $items = [];
        $l = 0;
        $n = 0;

        while (count($items) < $limit) {
            $legacyHead = $slice->items[$l] ?? null;
            $nativeHead = $natives[$n] ?? null;

            if ($legacyHead === null && ($nativeHead === null || $slice->end !== null)) {
                break;
            }

            if ($legacyHead !== null && ($nativeHead === null || self::legacyFirst($sort, $legacyHead, $nativeHead, $now))) {
                $items[] = $legacyHead;
                $l++;
            } elseif ($nativeHead !== null) {
                $items[] = $nativeHead['item'];
                $n++;
            }
        }

        $legacyNext = match (true) {
            $legacyAt === null => null,
            $l === count($slice->items) => $slice->end,
            $l > 0 => $slice->after[$l - 1],
            default => $legacyAt,
        };
        $nativeNext = match (true) {
            $n === count($natives) => null,
            $n > 0 => [$natives[$n - 1]['key'], $natives[$n - 1]['item']->number],
            default => $nativeAt,
        };

        return new ListingPage($items, $this->cursor($sort, $legacyNext, $nativeNext));
    }

    public function count(SearchFilters $filters, SourceContext $context): int
    {
        return $this->legacy->count($filters, $context) + $this->native->count($filters);
    }

    public function newSince(SearchFilters $filters, int $since, SourceContext $context): int
    {
        return $this->legacy->newSince($filters, $since, $context) + $this->native->newSince($filters, $since);
    }

    public function flow(SearchFilters $filters, SourceContext $context): FlowEstimate
    {
        $flow = $this->legacy->flow($filters, $context);
        $week = $this->native->week($filters);

        return $week === 0 ? $flow : new FlowEstimate($flow->week + $week, $flow->days, $flow->options);
    }

    public function map(SearchFilters $filters, SourceContext $context): MapPoints
    {
        $map = $this->legacy->map($filters, $context);
        $points = $this->native->points($filters, $context);

        return $points === [] ? $map : new MapPoints([...$map->points, ...$points], $map->total + count($points), $map->withPoint + count($points));
    }

    public function details(int $number, SourceContext $context): ListingDetails
    {
        return ListingNumber::isNative($number) ? $this->native->details($number, $context) : $this->legacy->details($number, $context);
    }

    public function preview(int $number, SourceContext $context): ListingSummary
    {
        return ListingNumber::isNative($number) ? $this->native->preview($number, $context) : $this->legacy->preview($number, $context);
    }

    public function previews(array $numbers, SourceContext $context): array
    {
        $native = array_values(array_filter($numbers, ListingNumber::isNative(...)));
        $legacy = array_values(array_filter($numbers, fn (int $number): bool => ! ListingNumber::isNative($number)));
        $previews = ($legacy === [] ? [] : $this->legacy->previews($legacy, $context))
            + ($native === [] ? [] : $this->native->previews($native, $context));
        $ordered = [];

        foreach ($numbers as $number) {
            if (isset($previews[$number])) {
                $ordered[$number] = $previews[$number];
            }
        }

        return $ordered;
    }

    public function hasContact(int $number, SourceContext $context): bool
    {
        return ListingNumber::isNative($number) ? false : $this->legacy->hasContact($number, $context);
    }

    public function authorPhoneLabel(int $number, SourceContext $context): ?string
    {
        return ListingNumber::isNative($number) ? null : $this->legacy->authorPhoneLabel($number, $context);
    }

    public function contact(int $number, SourceContext $context): ListingContact
    {
        if (ListingNumber::isNative($number)) {
            throw new ContactUnavailable;
        }

        return $this->legacy->contact($number, $context);
    }

    public function translation(int $number, SourceContext $context): ListingTranslation
    {
        if (ListingNumber::isNative($number)) {
            throw new SourceNotFound('Listing not found.');
        }

        return $this->legacy->translation($number, $context);
    }

    /**
     * The native candidates after the cursor's native position, each with its key.
     *
     * @param  array{0: float|null, 1: int}|array{}  $after
     * @return list<array{item: ListingSummary, key: float|null}>
     */
    private function natives(ListingQuery $query, SourceContext $context, array $after, CarbonImmutable $now): array
    {
        $keyed = array_map(
            fn (ListingSummary $item): array => ['item' => $item, 'key' => FeedSortKey::of($query->sort, $item, $now)],
            $this->native->feedItems($query->filters, $query->sort, $context, $now),
        );

        if ($after === []) {
            return $keyed;
        }

        [$key, $number] = $after;

        return array_values(array_filter($keyed, fn (array $entry): bool => FeedSortKey::precedes($query->sort, $key, $number, $entry['key'], $entry['item']->number)));
    }

    /** @param  array{item: ListingSummary, key: float|null}  $native */
    private static function legacyFirst(ListingSort $sort, ListingSummary $legacy, array $native, CarbonImmutable $now): bool
    {
        $key = FeedSortKey::of($sort, $legacy, $now);

        return ($key === null && $sort === ListingSort::New)
            || FeedSortKey::precedes($sort, $key, $legacy->number, $native['key'], $native['item']->number);
    }

    /**
     * The next cursor: `null` when both streams have ended, legacy's own `l1.` once the natives have, else `m1.`; one too
     * long for the client to send back ends the list, with an error logged.
     *
     * @param  array{0: float|null, 1: int}|array{}|null  $native
     */
    private function cursor(ListingSort $sort, ?LegacyFeedCursor $legacy, ?array $native): ?string
    {
        if ($native === null) {
            return $legacy === null ? null : $this->legacy->encodedCursor($legacy);
        }

        $encoded = (new MergeCursor($sort, $legacy, $native))->encode();

        if ($encoded === null) {
            Log::error('A mixed feed cursor is too long to pass on; the list ends here.', ['sort' => $sort->value]);
        }

        return $encoded;
    }
}
