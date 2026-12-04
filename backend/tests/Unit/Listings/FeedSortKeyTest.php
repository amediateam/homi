<?php

use App\Enums\ListingSort;
use App\Services\Listings\FeedSortKey;
use App\Services\Sources\Data\ListingSummary;
use Carbon\CarbonImmutable;
use Tests\Support\ListingArrays;
use Tests\TestCase;

/*
 * WP-86 "Cross-source order": one key rule reads a legacy item and a native one alike, and `precedes()` makes the order
 * total.
 */

uses(TestCase::class);

/** @param  array<string, mixed>  $overrides */
function sortKeyItem(array $overrides = [], bool $native = false): ListingSummary
{
    return ListingSummary::fromArray(ListingArrays::preview([
        ...($native ? ['number' => 10000001, 'origin' => 'native'] : []),
        ...$overrides,
    ]));
}

function sortKeyNow(): CarbonImmutable
{
    return CarbonImmutable::parse('2026-11-14 15:20:00', 'Asia/Tashkent');
}

it('keys an item by its sort, the same for either origin', function (ListingSort $sort, array $overrides, ?float $key): void {
    expect(FeedSortKey::of($sort, sortKeyItem($overrides), sortKeyNow()))->toBe($key)
        ->and(FeedSortKey::of($sort, sortKeyItem($overrides, native: true), sortKeyNow()))->toBe($key);
})->with([
    'new from posted.at' => [ListingSort::New, ['posted' => ['label' => 'x', 'when' => 'вчера', 'at' => '2026-11-13T08:10:00+00:00']], 1794557400.0],
    'new from posted.at without a zone, read in Tashkent' => [ListingSort::New, ['posted' => ['label' => 'x', 'when' => 'вчера', 'at' => '2026-11-13T13:10:00']], 1794557400.0],
    'new from posted.when' => [ListingSort::New, ['posted' => ['label' => 'x', 'when' => 'вчера', 'at' => null]], 1794596400.0],
    'new from posted.when, with spaces and capitals' => [ListingSort::New, ['posted' => ['label' => 'x', 'when' => '  Вчера ', 'at' => null]], 1794596400.0],
    'new from posted.when after an unreadable at' => [ListingSort::New, ['posted' => ['label' => 'x', 'when' => 'вчера', 'at' => 'later']], 1794596400.0],
    'new for today' => [ListingSort::New, ['posted' => ['label' => 'x', 'when' => 'сегодня', 'at' => null]], 1794651600.0],
    'cheap from price.usd' => [ListingSort::Cheap, ['price' => ['display' => '$600', 'period' => null, 'alt' => null, 'notes' => [], 'usd' => 600, 'kind' => null]], 600.0],
    'expensive from price.usd' => [ListingSort::Expensive, ['price' => ['display' => '$1 250', 'period' => null, 'alt' => null, 'notes' => [], 'usd' => 1250, 'kind' => null]], 1250.0],
    'deal from market.median_delta' => [ListingSort::Deal, ['market' => ['label' => null, 'median_delta' => -0.15, 'tone' => 'good']], -0.15],
    'deal at the median' => [ListingSort::Deal, ['market' => ['label' => null, 'median_delta' => 0.0, 'tone' => null]], 0.0],
    'center from center_km' => [ListingSort::Center, ['center_km' => 4.2], 4.2],
    'ppm is never keyed' => [ListingSort::Ppm, [], null],
]);

it('gives no key to an item without one', function (ListingSort $sort, array $overrides): void {
    expect(FeedSortKey::of($sort, sortKeyItem($overrides), sortKeyNow()))->toBeNull()
        ->and(FeedSortKey::of($sort, sortKeyItem($overrides, native: true), sortKeyNow()))->toBeNull();
})->with([
    'new without at and an unreadable when' => [ListingSort::New, ['posted' => ['label' => 'x', 'when' => 'когда-то', 'at' => null]]],
    'new with an empty when' => [ListingSort::New, ['posted' => ['label' => 'x', 'when' => '', 'at' => null]]],
    'new with both unreadable' => [ListingSort::New, ['posted' => ['label' => 'x', 'when' => 'когда-то', 'at' => 'x']]],
    'cheap without a price' => [ListingSort::Cheap, ['price' => null]],
    'cheap without a USD amount' => [ListingSort::Cheap, ['price' => ['display' => 'x', 'period' => null, 'alt' => null, 'notes' => [], 'usd' => null, 'kind' => null]]],
    'expensive without a price' => [ListingSort::Expensive, ['price' => null]],
    'deal without a delta' => [ListingSort::Deal, ['market' => ['label' => null, 'median_delta' => null, 'tone' => null]]],
    'center without a distance' => [ListingSort::Center, ['center_km' => null]],
]);

it('takes the time of posted.at before the label', function (): void {
    $item = sortKeyItem(['posted' => ['label' => 'x', 'when' => 'сегодня', 'at' => '2026-11-01T00:00:00+00:00']]);

    expect(FeedSortKey::of(ListingSort::New, $item, sortKeyNow()))->toBe(1793491200.0);
});

it('orders by the direction of each sort', function (ListingSort $sort, float $first, float $second): void {
    expect(FeedSortKey::precedes($sort, $first, 100001, $second, 10000001))->toBeTrue()
        ->and(FeedSortKey::precedes($sort, $second, 10000001, $first, 100001))->toBeFalse();
})->with([
    'new, the later first' => [ListingSort::New, 1794596400.0, 1794557400.0],
    'expensive, the dearer first' => [ListingSort::Expensive, 900.0, 600.0],
    'cheap, the cheaper first' => [ListingSort::Cheap, 600.0, 900.0],
    'deal, the lower delta first' => [ListingSort::Deal, -0.2, -0.1],
    'deal, a negative before a positive' => [ListingSort::Deal, -0.01, 0.01],
    'center, the nearer first' => [ListingSort::Center, 1.5, 4.2],
]);

it('puts an item without a key after any key, whichever the order of the arguments', function (ListingSort $sort, float $key): void {
    expect(FeedSortKey::precedes($sort, $key, 100001, null, 10000001))->toBeTrue()
        ->and(FeedSortKey::precedes($sort, null, 10000001, $key, 100001))->toBeFalse()
        ->and(FeedSortKey::precedes($sort, $key, 10000001, null, 100001))->toBeTrue()
        ->and(FeedSortKey::precedes($sort, null, 100001, $key, 10000001))->toBeFalse();
})->with([
    'new' => [ListingSort::New, 1794596400.0],
    'cheap' => [ListingSort::Cheap, 600.0],
    'expensive' => [ListingSort::Expensive, 600.0],
    'deal' => [ListingSort::Deal, 0.0],
    'center' => [ListingSort::Center, 0.0],
]);

it('puts the higher number first on equal keys', function (ListingSort $sort, ?float $key): void {
    expect(FeedSortKey::precedes($sort, $key, 10000002, $key, 10000001))->toBeTrue()
        ->and(FeedSortKey::precedes($sort, $key, 10000001, $key, 10000002))->toBeFalse()
        ->and(FeedSortKey::precedes($sort, $key, 10000001, $key, 100001))->toBeTrue()
        ->and(FeedSortKey::precedes($sort, $key, 100001, $key, 10000001))->toBeFalse();
})->with([
    'new' => [ListingSort::New, 1794596400.0],
    'cheap' => [ListingSort::Cheap, 600.0],
    'expensive' => [ListingSort::Expensive, 600.0],
    'deal' => [ListingSort::Deal, -0.1],
    'center' => [ListingSort::Center, 2.0],
    'two items without a key, new' => [ListingSort::New, null],
    'two items without a key, cheap' => [ListingSort::Cheap, null],
    'two items without a key, center' => [ListingSort::Center, null],
]);

it('is a total order: no item precedes itself, and exactly one of two different items comes first', function (): void {
    $items = [[600.0, 100001], [600.0, 10000001], [null, 100002], [null, 10000002], [900.0, 100003]];

    foreach (ListingSort::cases() as $sort) {
        foreach ($items as [$a, $na]) {
            expect(FeedSortKey::precedes($sort, $a, $na, $a, $na))->toBeFalse();

            foreach ($items as [$b, $nb]) {
                if ($na !== $nb) {
                    expect(FeedSortKey::precedes($sort, $a, $na, $b, $nb))->not->toBe(FeedSortKey::precedes($sort, $b, $nb, $a, $na));
                }
            }
        }
    }
});
