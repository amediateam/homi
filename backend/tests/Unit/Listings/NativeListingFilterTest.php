<?php

use App\Services\Listings\Native\NativeListingFilter;
use App\Services\Search\SearchFilters;
use Carbon\CarbonImmutable;
use Database\Factories\RadarFactory;
use Tests\Support\NativeFilterCases;
use Tests\TestCase;

/*
 * WP-86 "Filters on native rows": the 25 keys on a row, each at its edges (the table shared with `FilterAgreementTest`),
 * and the keys where the feed differs from WP-84's demand rule: `posted_days`, the renovation map, `market`.
 */

uses(TestCase::class);

/** @param  array<string, mixed>  $overrides */
function nativeFilters(array $overrides = []): SearchFilters
{
    return SearchFilters::fromNormalised([...RadarFactory::DEFAULT_FILTERS, ...$overrides]);
}

it('decides each key at its edges', function (array $filters, array $row, bool $matches): void {
    expect(NativeListingFilter::matches(nativeFilters($filters), NativeFilterCases::row($row), CarbonImmutable::now()))->toBe($matches);
})->with(NativeFilterCases::cases());

it('reads the current time when none is given', function (): void {
    expect(NativeListingFilter::matches(nativeFilters(['posted_days' => 3]), NativeFilterCases::row()))->toBeTrue();
});

it('takes posted_days as published within that many days', function (?int $days, ?int $publishedDaysAgo, bool $matches): void {
    $now = CarbonImmutable::parse('2026-11-14 15:20:00', 'Asia/Tashkent');
    $row = NativeFilterCases::row(['publishedAt' => $publishedDaysAgo === null ? null : $now->subDays($publishedDaysAgo)]);

    expect(NativeListingFilter::matches(nativeFilters(['posted_days' => $days]), $row, $now))->toBe($matches);
})->with([
    'two days ago within three' => [3, 2, true],
    'two days ago within one' => [1, 2, false],
    'exactly at the limit' => [2, 2, true],
    'published now' => [1, 0, true],
    'never published and a limit' => [3, null, false],
    'never published, no limit' => [null, null, true],
    'long ago, no limit' => [null, 90, true],
]);

it('takes posted_days against the time given', function (): void {
    $row = NativeFilterCases::row(['publishedAt' => CarbonImmutable::parse('2026-11-10 12:00:00', 'Asia/Tashkent')]);
    $filters = nativeFilters(['posted_days' => 2]);

    expect(NativeListingFilter::matches($filters, $row, CarbonImmutable::parse('2026-11-11 12:00:00', 'Asia/Tashkent')))->toBeTrue()
        ->and(NativeListingFilter::matches($filters, $row, CarbonImmutable::parse('2026-11-14 12:00:00', 'Asia/Tashkent')))->toBeFalse();
});

it('reads the renovation through the map of the config', function (array $map, ?string $rowRenovation, array $filter, bool $matches): void {
    config(['owner.renovation_map' => $map]);

    expect(NativeListingFilter::matches(nativeFilters(['renovation' => $filter]), NativeFilterCases::row(['renovation' => $rowRenovation])))->toBe($matches);
})->with([
    'a code onto two codes, the second' => [['euro' => ['euro', 'designer']], 'euro', ['designer'], true],
    'a code onto two codes, the first' => [['euro' => ['euro', 'designer']], 'euro', ['euro'], true],
    'a code onto two codes, neither' => [['euro' => ['euro', 'designer']], 'euro', ['cosmetic'], false],
    'one code onto another' => [['cosmetic' => ['euro']], 'cosmetic', ['euro'], true],
    'the identity no longer holds' => [['cosmetic' => ['euro']], 'cosmetic', ['cosmetic'], false],
    'a code the map does not know' => [['euro' => ['euro']], 'cosmetic', ['cosmetic'], false],
    'no code on the row' => [['euro' => ['euro']], null, ['euro'], false],
    'an empty mapping' => [['euro' => []], 'euro', ['euro'], false],
    'a mapping that is not a list of codes' => [['euro' => 'euro'], 'euro', ['euro'], false],
    'codes that are not strings' => [['euro' => [1, null, 'euro']], 'euro', ['euro'], true],
]);

it('lists the codes of a renovation', function (): void {
    config(['owner.renovation_map' => ['euro' => ['euro', 'designer'], 'none' => ['none']]]);

    expect(NativeListingFilter::renovations('euro'))->toBe(['euro', 'designer'])
        ->and(NativeListingFilter::renovations('none'))->toBe(['none'])
        ->and(NativeListingFilter::renovations('cosmetic'))->toBe([])
        ->and(NativeListingFilter::renovations(null))->toBe([]);
});

it('does not read the market, which the normaliser strips for rent', function (): void {
    expect(NativeListingFilter::matches(nativeFilters(['market' => 'secondary']), NativeFilterCases::row()))->toBeTrue()
        ->and(NativeListingFilter::matches(nativeFilters(['market' => 'new']), NativeFilterCases::row()))->toBeTrue();
});

it('does not read a status, a listed flag or a number: the source filters what is listed', function (): void {
    $row = NativeFilterCases::row(['number' => 10000099, 'listed' => false]);

    expect(NativeListingFilter::matches(nativeFilters(), $row))->toBeTrue();
});
