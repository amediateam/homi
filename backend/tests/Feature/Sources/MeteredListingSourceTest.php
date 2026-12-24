<?php

use App\Enums\AccessReason;
use App\Events\Listings\ListingWithdrawn;
use App\Exceptions\AccessDenied;
use App\Exceptions\Listings\ContactUnavailable;
use App\Exceptions\Listings\DailyLimitReached;
use App\Exceptions\Listings\TranslationUnavailable;
use App\Exceptions\Sources\LegacyBusy;
use App\Exceptions\Sources\LegacyContractError;
use App\Exceptions\Sources\SourceNotFound;
use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Search\ListingQuery;
use App\Services\Search\SearchFilters;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use App\Services\Telegram\Metrics\BotMetrics;
use Illuminate\Support\Facades\Event;
use Tests\Support\FakeListingSource;
use Tests\Support\FilterArrays;

/*
 * WP-70: every call of a listing source that `SourceManager` gives out is counted by feature and result in
 * `source_calls_total`, and its answer or its exception passes unchanged. That `meta.source` still says `native` for a
 * native number on the legacy driver is proven by `Listings/Native/NativeRoutingTest`.
 */

function meteredFeed(): ListingQuery
{
    return new ListingQuery(SearchFilters::fromNormalised(FilterArrays::defaults()));
}

it('counts an answered call under its feature and passes the answer on', function (): void {
    FakeListingSource::bind()->withItems([100001 => [], 100002 => []])->count = 7;
    $context = SourceContext::system();
    $manager = app(SourceManager::class);

    $page = $manager->listings('source.listings.feed', $context)->source->feed(meteredFeed(), $context);
    $manager->listings('source.listings.feed', $context)->source->feed(meteredFeed(), $context);
    $count = $manager->listings('source.listings.count', $context)->source->count(meteredFeed()->filters, $context);

    expect(array_map(fn (object $item): int => $item->number, $page->items))->toBe([100001, 100002])
        ->and($count)->toBe(7)
        ->and(app(BotMetrics::class)->read('source_calls_total'))->toBe([
            'feature=source.listings.count,result=ok' => 1,
            'feature=source.listings.feed,result=ok' => 2,
        ]);
});

it('counts a failed call by what went wrong and throws the same exception', function (Throwable $failure, string $result): void {
    FakeListingSource::bind()->failure = $failure;
    $context = SourceContext::system();
    $source = app(SourceManager::class)->listings('source.listings.feed', $context)->source;
    $thrown = null;

    try {
        $source->feed(meteredFeed(), $context);
    } catch (Throwable $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBe($failure)
        ->and(app(BotMetrics::class)->read('source_calls_total'))->toBe(["feature=source.listings.feed,result={$result}" => 1]);
})->with([
    'a contract error, which is a source that is unavailable too' => [LegacyContractError::key('/api/feed', 'items'), 'contract_error'],
    'no place in the limiter, which is a source that is unavailable too' => [new LegacyBusy, 'busy'],
    'an unknown listing' => [new SourceNotFound, 'not_found'],
    'no contact' => [new ContactUnavailable, 'refused'],
    'the daily limit' => [new DailyLimitReached(60), 'refused'],
    'legacy paused' => [new AccessDenied(AccessReason::Paused), 'refused'],
    'the source is down' => [new SourceUnavailable, 'unavailable'],
    'the translation is down' => [new TranslationUnavailable, 'unavailable'],
    'a bug' => [new RuntimeException('Synthetic failure.'), 'error'],
]);

it('does not count the 404 of a listing HOMI took down itself', function (): void {
    Event::fake([ListingWithdrawn::class]);
    $this->artisan('delivery:withdraw', ['number' => '100001', '--by' => 'operator-test', '--reason' => 'author request'])->assertSuccessful();
    $before = app(BotMetrics::class)->read('source_calls_total');
    $context = SourceContext::system();
    $source = app(SourceManager::class)->listings('source.listings.card', $context)->source;

    expect(fn () => $source->details(100001, $context))->toThrow(SourceNotFound::class)
        ->and(app(BotMetrics::class)->read('source_calls_total'))->toBe($before);
});
