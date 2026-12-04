<?php

use App\Enums\ListingSort;
use App\Models\HarvestedMedian;
use App\Models\HiddenListing;
use App\Models\User;
use App\Services\Listings\MergeCursor;
use App\Services\Listings\Native\NativeListingSource;
use App\Services\Sources\Data\GeoPoint;
use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\Legacy\LegacyFeedCursor;
use ArrayObject;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LegacyFixtures;
use Tests\Support\NativeListings;

/*
 * WP-86, test 7: the feed of the legacy driver merged with HOMI's own listings, per sort — the merged order is the
 * sorted union (checked against an order written here, not `FeedSortKey`), a full cursor walk delivers every item
 * once, a page never exceeds `limit`, a short legacy slice holds the natives back, a legacy item without a key keeps
 * its place, the overlay hides a native number, `meta.source` stays `legacy`, and a sale search has no native item.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake();
    config(['legacy.media.public_url' => LegacyFixtures::MEDIA, 'legacy.rate.per_second' => 1000]);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 12:00:00', 'UTC'));
    NativeListings::onLegacy();
});

/** The centre of the stub reference's Tashkent. */
const MIXED_CENTRE = [41.3111, 69.2797];

/**
 * Five native listings whose keys interleave the legacy keys of `mixedLegacyKeys()`: legacy key i·10 (in the sort's
 * own unit), natives at 15, 45, 75, 105 and 135.
 *
 * @return list<int> their numbers
 */
function mixedNatives(ListingSort $sort): array
{
    HarvestedMedian::factory()->create(['value_usd' => 1000]);
    $numbers = [];

    foreach ([15, 45, 75, 105, 135] as $i => $key) {
        $columns = match ($sort) {
            ListingSort::New => ['published_at' => now()->subMinutes(200 - $key)],
            ListingSort::Cheap, ListingSort::Expensive => ['price' => 300 + $key, 'price_usd' => 300 + $key],
            ListingSort::Deal => ['price' => 1000 + $key - 80, 'price_usd' => 1000 + $key - 80],
            ListingSort::Center => ['shown_location' => new GeoPoint(MIXED_CENTRE[0] + $key / 10 / 111.19508, MIXED_CENTRE[1])],
            ListingSort::Ppm => [],
        };
        $numbers[] = NativeListings::publish(['number' => 10000101 + $i, ...$columns])->number;
    }

    return $numbers;
}

/**
 * 15 legacy items in the sort's own order, keys 10 … 150 in the units `mixedNatives()` uses.
 *
 * @return list<array{id: int, key: float}>
 */
function mixedLegacyKeys(ListingSort $sort): array
{
    $keys = array_map(fn (int $i): int => $i * 10, range(1, 15));

    if ($sort === ListingSort::New || $sort === ListingSort::Expensive) {
        $keys = array_reverse($keys);
    }

    return array_map(fn (int $i, int $key): array => ['id' => 100100 + $i, 'key' => (float) $key], array_keys($keys), $keys);
}

/** The legacy value of a key in the units of `mixedNatives()`. */
function mixedLegacyValue(ListingSort $sort, float $key): int|float
{
    return match ($sort) {
        ListingSort::New => now()->subMinutes((int) (200 - $key))->getTimestamp(),
        ListingSort::Cheap, ListingSort::Expensive => (int) (300 + $key),
        ListingSort::Deal => round(($key - 80) / 1000, 4),
        ListingSort::Center => round($key / 10, 1),
        ListingSort::Ppm => 0,
    };
}

/**
 * The expected merged order: every item by its key in the sort's direction, the higher number first on a tie.
 *
 * @param  list<array{number: int, key: float}>  $items
 * @return list<int>
 */
function mixedExpected(ListingSort $sort, array $items): array
{
    $descending = $sort === ListingSort::New || $sort === ListingSort::Expensive;
    usort($items, fn (array $a, array $b): int => $a['key'] === $b['key'] ? $b['number'] <=> $a['number'] : ($descending ? $b['key'] <=> $a['key'] : $a['key'] <=> $b['key']));

    return array_column($items, 'number');
}

/** @return list<int> the merged order expected for the sort's legacy and native items */
function mixedSetUp(ListingSort $sort, int $legacyPage = 20): array
{
    $natives = mixedNatives($sort);
    $legacy = mixedLegacyKeys($sort);
    NativeListings::legacyFeed(array_map(fn (array $item): array => NativeListings::legacyItem($item['id'], $sort, mixedLegacyValue($sort, $item['key'])), $legacy), $legacyPage);
    $items = array_map(fn (array $item): array => ['number' => $item['id'], 'key' => $item['key']], $legacy);

    foreach ($natives as $i => $number) {
        $items[] = ['number' => $number, 'key' => (float) [15, 45, 75, 105, 135][$i]];
    }

    return mixedExpected($sort, $items);
}

dataset('mixed sorts', [ListingSort::New, ListingSort::Cheap, ListingSort::Expensive, ListingSort::Deal, ListingSort::Center]);

it('orders both kinds into one list per sort, and a cursor walk delivers each once', function (ListingSort $sort): void {
    $expected = mixedSetUp($sort);

    $first = NativeListings::page($sort, limit: 20);
    $walk = NativeListings::walk($sort, 7);

    expect(NativeListings::numbers($first->items))->toBe(array_slice($expected, 0, 20))
        ->and($walk['numbers'])->toBe($expected)
        ->and(max(array_map(count(...), $walk['pages'])))->toBeLessThanOrEqual(7)
        ->and($first->nextCursor)->toBeNull();
})->with('mixed sorts');

it('walks the same order with legacy pages of five and pages of three', function (ListingSort $sort): void {
    $expected = mixedSetUp($sort, legacyPage: 5);

    expect(NativeListings::walk($sort, 3)['numbers'])->toBe($expected);
})->with('mixed sorts');

it('holds the natives back while the legacy slice runs out before the legacy stream does', function (): void {
    config(['legacy.feed.top_up_pages' => 0]);
    $expected = mixedSetUp(ListingSort::Cheap, legacyPage: 5);

    $first = NativeListings::page(ListingSort::Cheap, limit: 10);

    expect(NativeListings::numbers($first->items))->toBe([100100, 10000101, 100101, 100102, 100103, 10000102, 100104])
        ->and(NativeListings::walk(ListingSort::Cheap, 10)['numbers'])->toBe($expected);
});

it('puts a native item before a legacy item without a key outside the order by new: such an item sorts last', function (ListingSort $sort, int $first): void {
    NativeListings::publish(['number' => 10000201, 'price' => 200, 'price_usd' => 200]);
    NativeListings::legacyFeed([
        NativeListings::legacyItem(100201, $sort, $first),
        NativeListings::legacyItem(100202, $sort, null),
        NativeListings::legacyItem(100203, $sort, null),
    ]);

    expect(NativeListings::numbers(NativeListings::page($sort)->items))->toBe([100201, 10000201, 100202, 100203]);
})->with([
    'cheap' => [ListingSort::Cheap, 100],
    'expensive' => [ListingSort::Expensive, 300],
]);

it('reads the dollar amount of the price text when legacy omits usd', function (string $price, array $order): void {
    NativeListings::publish(['number' => 10000201, 'price' => 300, 'price_usd' => 300]);
    NativeListings::legacyFeed([
        ['id' => 100201, 'price' => '$250/мес'],
        ['id' => 100202, 'price' => $price],
    ]);

    expect(NativeListings::numbers(NativeListings::page(ListingSort::Cheap)->items))->toBe($order);
})->with([
    'the display' => ['$1 500/мес', [100201, 10000201, 100202]],
    'the alt' => ['3,5 млн сум/мес (≈ $280)', [100201, 100202, 10000201]],
    'below the native' => ['$280/мес', [100201, 100202, 10000201]],
    'no dollar amount' => ['договорная', [100201, 10000201, 100202]],
]);

it('keeps a legacy item without a posting time before every native item in the order by new', function (): void {
    NativeListings::publish(['number' => 10000201, 'published_at' => now()->subMinute()]);
    NativeListings::legacyFeed([
        ['id' => 100201, 'price' => '$300/мес', 'usd' => 300, 'age' => 'Опубликовано · когда-то'],
        NativeListings::legacyItem(100202, ListingSort::New, now()->subHour()->getTimestamp()),
    ]);

    expect(NativeListings::numbers(NativeListings::page(ListingSort::New)->items))->toBe([100201, 10000201, 100202]);
});

it('puts the native item first on an equal key', function (): void {
    NativeListings::publish(['number' => 10000201, 'price' => 300, 'price_usd' => 300]);
    NativeListings::legacyFeed([NativeListings::legacyItem(100201, ListingSort::Cheap, 300)]);

    expect(NativeListings::numbers(NativeListings::page(ListingSort::Cheap)->items))->toBe([10000201, 100201]);
});

it('answers page one without native candidates as the legacy feed alone', function (): void {
    NativeListings::legacyFeed(array_map(fn (int $i): array => NativeListings::legacyItem(100300 + $i, ListingSort::Cheap, 100 + $i), range(1, 30)));

    $page = NativeListings::page(ListingSort::Cheap, limit: 20);

    expect(NativeListings::numbers($page->items))->toBe(range(100301, 100320))
        ->and($page->nextCursor)->toStartWith(LegacyFeedCursor::PREFIX);
});

it('continues an l1. cursor with the legacy stream alone', function (): void {
    mixedSetUp(ListingSort::Cheap);

    $page = NativeListings::page(ListingSort::Cheap, (new LegacyFeedCursor(null, 3))->encode(), 50);

    expect(NativeListings::numbers($page->items))->toBe(range(100103, 100114));
});

it('ends the list on a cursor of another sort, another prefix or garbage', function (string $cursor): void {
    mixedSetUp(ListingSort::Cheap);

    $page = NativeListings::page(ListingSort::Cheap, $cursor);

    expect($page->items)->toBe([])->and($page->nextCursor)->toBeNull();
})->with([
    'another sort' => fn (): string => (string) (new MergeCursor(ListingSort::New, new LegacyFeedCursor(null, 0), []))->encode(),
    'another prefix' => 's1.eyJ9',
    'garbage' => 'm1.!!!',
]);

it('switches to the legacy cursor once the natives have run out', function (): void {
    mixedSetUp(ListingSort::Cheap);

    $page = NativeListings::page(ListingSort::Cheap, limit: 18);

    expect(NativeListings::numbers($page->items))->toContain(10000105)
        ->and($page->nextCursor)->toStartWith(LegacyFeedCursor::PREFIX);
});

it('has no native item in a sale search, a daily-rent search or with the public switch off', function (array $filters, bool $public): void {
    config(['owner.public' => $public]);
    NativeListings::publish(['number' => 10000201]);
    NativeListings::legacyFeed([NativeListings::legacyItem(100201, ListingSort::New, now()->subHour()->getTimestamp())]);
    $context = NativeListings::context();

    $page = NativeListings::page(ListingSort::New, context: $context, filters: $filters);

    expect(NativeListings::numbers($page->items))->not->toContain(10000201);
})->with([
    'sale' => [['deal' => 'sale', 'types' => ['apartment']], true],
    'daily rent' => [['deal' => 'rent_daily'], true],
    'switch off' => [[], false],
]);

it('answers GET /listings with meta.source legacy, origin native on the native items, and the caller\'s hidden native number left out', function (): void {
    $user = User::factory()->create();
    $shown = NativeListings::publish(['number' => 10000201, 'published_at' => now()->subMinutes(5)]);
    $hidden = NativeListings::publish(['number' => 10000202, 'published_at' => now()->subMinutes(10)]);
    HiddenListing::factory()->for($user)->create(['listing_number' => $hidden->number]);
    NativeListings::legacyFeed([NativeListings::legacyItem(100201, ListingSort::New, now()->subHour()->getTimestamp())]);
    Sanctum::actingAs($user, ['app:read']);

    $response = $this->getJson('/api/v1/listings?city=tashkent&deal=rent_long&sort=new');

    $response->assertOk()->assertJsonPath('meta.source', 'legacy');
    expect(array_column($response->json('data'), 'number'))->toBe([10000201, 100201])
        ->and($response->json('data.0.origin'))->toBe('native')
        ->and($response->json('data.1.origin'))->toBe('legacy');
    expect(NativeListingSource::public())->toBeTrue();
});

it('presents a native feed item as a preview of the card', function (): void {
    $listing = NativeListings::publish(['number' => 10000201]);
    NativeListings::legacyFeed([]);

    $item = NativeListings::page(ListingSort::New)->items[0];

    expect($item)->toBeInstanceOf(ListingSummary::class)
        ->and($item->number)->toBe($listing->number)
        ->and($item->isOwner)->toBeTrue()
        ->and($item->ownerVerified)->toBeTrue()
        ->and($item->location?->lat)->toBe($listing->shown_location?->lat);
});

it('repeats and skips no legacy item when the first legacy page changes after a page that took a native item', function (array $arrived, array $left): void {
    NativeListings::publish(['number' => 10000201, 'published_at' => now()->subMinutes(35)]);
    $stream = fn (array $ids): array => array_map(fn (int $id): array => NativeListings::legacyItem($id, ListingSort::New, now()->subMinutes(10 * ($id - 100400))->getTimestamp()), $ids);
    $items = new ArrayObject($stream(range(100401, 100440)));
    NativeListings::legacyFeed($items);

    $first = NativeListings::page(ListingSort::New, null, 20);
    expect(NativeListings::numbers($first->items))->toBe([100401, 100402, 100403, 10000201, ...range(100404, 100419)]);

    $items->exchangeArray([
        ...array_map(fn (int $id): array => NativeListings::legacyItem($id, ListingSort::New, now()->getTimestamp()), $arrived),
        ...$stream(array_values(array_diff(range(100401, 100440), $left))),
    ]);
    $rest = [];

    for ($cursor = $first->nextCursor; $cursor !== null; $cursor = $page->nextCursor) {
        $page = NativeListings::page(ListingSort::New, $cursor, 20);
        $rest = [...$rest, ...NativeListings::numbers($page->items)];
    }

    expect($rest)->toBe(array_values(array_diff(range(100420, 100440), $left)));
})->with([
    'three arrived at the top' => [[100501, 100502, 100503], []],
    'two left above the cut' => [[], [100405, 100410]],
]);

it('walks a page of native items alone while the legacy slice waits, then the legacy stream from its start', function (int $limit): void {
    foreach ([10000201, 10000202, 10000203] as $offset => $number) {
        NativeListings::publish(['number' => $number, 'published_at' => now()->subMinutes(1 + $offset)]);
    }
    NativeListings::legacyFeed(array_map(fn (int $id): array => NativeListings::legacyItem($id, ListingSort::New, now()->subHours($id - 100400)->getTimestamp()), range(100401, 100405)));

    $walk = NativeListings::walk(ListingSort::New, $limit);

    expect($walk['numbers'])->toBe([10000201, 10000202, 10000203, 100401, 100402, 100403, 100404, 100405])
        ->and($walk['pages'][0])->toBe(array_slice([10000201, 10000202, 10000203], 0, $limit));
})->with([1, 2, 3]);

it('walks the mixed feed over HTTP with the m1 cursor, every item once', function (): void {
    NativeListings::publish(['number' => 10000201, 'published_at' => now()->subMinutes(90)]);
    NativeListings::publish(['number' => 10000202, 'published_at' => now()->subMinutes(250)]);
    NativeListings::legacyFeed(array_map(fn (int $id): array => NativeListings::legacyItem($id, ListingSort::New, now()->subHours($id - 100400)->getTimestamp()), range(100401, 100410)));
    Sanctum::actingAs(User::factory()->create(), ['app:read']);
    $seen = [];
    $cursors = [];
    $query = 'city=tashkent&deal=rent_long&sort=new&limit=3';

    for ($cursor = null, $pages = 0; $pages === 0 || $cursor !== null; $pages++) {
        $response = $this->getJson('/api/v1/listings?'.$query.($cursor === null ? '' : '&cursor='.urlencode($cursor)))->assertOk()->assertJsonPath('meta.source', 'legacy');
        $seen = [...$seen, ...array_column($response->json('data'), 'number')];
        $cursor = $response->json('meta.next_cursor');
        $cursors[] = $cursor === null ? null : substr($cursor, 0, 3);
    }

    expect($seen)->toBe([100401, 10000201, 100402, 100403, 100404, 10000202, 100405, 100406, 100407, 100408, 100409, 100410])
        ->and($cursors)->toBe(['m1.', 'l1.', 'l1.', null]);
});
