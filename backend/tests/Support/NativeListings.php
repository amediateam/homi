<?php

namespace Tests\Support;

use App\Enums\ListingSort;
use App\Enums\SourceDriver;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Search\ListingQuery;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Contracts\ListingSource;
use App\Services\Sources\Data\ListingPage;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use ArrayObject;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Pennant\Feature;

/**
 * The mixed and native feeds' test kit (WP-86, WP-100). It selects a driver for all listing features, publishes
 * owner listings through WP-84's factory and can serve a synthetic legacy feed over `LegacyListingsHttp`.
 */
final class NativeListings
{
    /** The read features of the listing capability and the WP-43 writes. */
    public const array FEATURES = ['feed', 'count', 'new', 'flow', 'map', 'card', 'contact', 'translation'];

    public static function onLegacy(): void
    {
        self::on(SourceDriver::Legacy);
    }

    public static function onNative(): void
    {
        self::on(SourceDriver::Native);
    }

    private static function on(SourceDriver $driver): void
    {
        foreach (self::FEATURES as $method) {
            Feature::globally()->activate("source.listings.{$method}", ['everyone' => $driver->value]);
        }
    }

    /**
     * An active native listing in Tashkent at the factory's point, with overrides of its columns.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function publish(array $overrides = []): OwnerListing
    {
        return OwnerListing::factory()->active()->create($overrides);
    }

    /** The listing source of a feature as the controllers get it. */
    public static function source(string $method = 'feed', ?SourceContext $context = null): ListingSource
    {
        return app(SourceManager::class)->listings("source.listings.{$method}", $context ?? self::context())->source;
    }

    public static function context(string $locale = 'ru', string $currency = 'USD', ?User $user = null): SourceContext
    {
        return new SourceContext($locale, $currency, $user ?? User::factory()->create());
    }

    /** @param  array<string, mixed>  $overrides */
    public static function filters(array $overrides = []): SearchFilters
    {
        return SearchFilters::fromNormalised(FilterArrays::defaults($overrides));
    }

    public static function page(ListingSort $sort, ?string $cursor = null, int $limit = 20, ?SourceContext $context = null, array $filters = []): ListingPage
    {
        $context ??= self::context();

        return self::source('feed', $context)->feed(new ListingQuery(self::filters($filters), $sort, $cursor, $limit), $context);
    }

    /**
     * Every page from the first, following the cursor; at most 200 pages.
     *
     * @return array{numbers: list<int>, pages: list<list<int>>}
     */
    public static function walk(ListingSort $sort, int $limit, ?SourceContext $context = null): array
    {
        $context ??= self::context();
        $numbers = [];
        $pages = [];
        $cursor = null;

        do {
            $page = self::page($sort, $cursor, $limit, $context);
            $pages[] = self::numbers($page->items);
            $numbers = [...$numbers, ...self::numbers($page->items)];
            $cursor = $page->nextCursor;
        } while ($cursor !== null && count($pages) < 200);

        return ['numbers' => $numbers, 'pages' => $pages];
    }

    /**
     * @param  list<ListingSummary>  $items
     * @return list<int>
     */
    public static function numbers(array $items): array
    {
        return array_map(fn (ListingSummary $item): int => $item->number, $items);
    }

    /**
     * Legacy answers a feed of the given items, already in its order, `$size` a page (cursors `p2`, `p3`, …); every
     * other path is answered from the golden fixtures. An item is `['id' => …]` plus the legacy keys of its sort:
     * `posted_at`, `usd` (with a `price` string), `median_delta`, `center_km`. Given an `ArrayObject`, every read
     * answers its items as they are then, so a test can change the stream between two pages.
     *
     * @param  list<array<string, mixed>>|ArrayObject<int, array<string, mixed>>  $items
     */
    public static function legacyFeed(array|ArrayObject $items, int $size = 20): void
    {
        LegacyListingsHttp::fake(function (Request $request) use ($items, $size): mixed {
            if (LegacyListingsHttp::path($request) !== '/api/feed') {
                return null;
            }

            parse_str(LegacyListingsHttp::query($request), $query);
            $cursor = $query['cursor'] ?? null;
            $page = $cursor === null ? 1 : (int) substr((string) $cursor, 1);
            $all = $items instanceof ArrayObject ? $items->getArrayCopy() : $items;
            $slice = array_slice($all, ($page - 1) * $size, $size);

            return Http::response([
                'items' => array_map(fn (array $item): array => ['photos_preview' => [], ...$item], $slice),
                'next_cursor' => $page * $size < count($all) ? 'p'.($page + 1) : null,
            ]);
        });
    }

    /**
     * A legacy item with the key of a sort: `new` → `posted_at` (Unix seconds), `cheap` / `expensive` → `usd`, `deal` →
     * `median_delta`, `center` → `center_km`; `null` leaves the key out.
     *
     * @return array<string, mixed>
     */
    public static function legacyItem(int $id, ListingSort $sort, int|float|null $key): array
    {
        $item = ['id' => $id, 'price' => '$300/мес', 'usd' => 300];

        if ($key === null) {
            return $sort === ListingSort::Cheap || $sort === ListingSort::Expensive ? ['id' => $id, 'price' => 'договорная'] : $item;
        }

        return match ($sort) {
            ListingSort::New => [...$item, 'posted_at' => CarbonImmutable::createFromTimestamp((int) $key)->toIso8601String()],
            ListingSort::Cheap, ListingSort::Expensive => ['id' => $id, 'price' => '$'.$key.'/мес', 'usd' => (int) $key],
            ListingSort::Deal => [...$item, 'median_delta' => (float) $key],
            ListingSort::Center => [...$item, 'center_km' => (float) $key],
            ListingSort::Ppm => $item,
        };
    }
}
