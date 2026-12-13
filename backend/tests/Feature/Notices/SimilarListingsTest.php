<?php

use App\Enums\ListingSort;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\HiddenListing;
use App\Services\Notices\SimilarListings;
use App\Services\Sources\SourceContext;
use Tests\Support\FakeListingSource;
use Tests\Support\NoticeFixtures;

it('queries the seekers feed and returns the first three remaining listings', function (): void {
    $request = NoticeFixtures::request();
    $listing = $request->ownerListing;
    $listing->update(['price_usd' => 600, 'rooms' => 2]);
    $source = FakeListingSource::bind()->withItems([
        $request->listing_number => [], 123401 => [], 123402 => [], 123403 => [], 123404 => [], 123405 => [],
    ]);
    HiddenListing::factory()->for($request->seeker)->create(['listing_number' => 123401]);
    $context = new SourceContext('uz', 'UZS', $request->seeker);

    $items = app(SimilarListings::class)->for($request, $context);

    expect(array_column($items, 'number'))->toBe([123402, 123403, 123404]);
    [$method, $query, $used] = $source->calls[0];
    expect($method)->toBe('feed')->and($query->sort)->toBe(ListingSort::New)->and($query->limit)->toBe(10)
        ->and($query->filters->city)->toBe($listing->city)->and($query->filters->roomsMin)->toBe(2)
        ->and($query->filters->roomsMax)->toBe(2)->and($query->filters->priceMin)->toBe(480)
        ->and($query->filters->priceMax)->toBe(720)->and($used)->toBe($context);
});

it('returns no similar listings when the source fails', function (Throwable $failure): void {
    $request = NoticeFixtures::request();
    FakeListingSource::bind()->failure = $failure;

    expect(app(SimilarListings::class)->for($request, new SourceContext('ru', 'USD', $request->seeker)))->toBe([]);
})->with([
    'down' => [new SourceUnavailable('down')],
    'unexpected' => [new RuntimeException('source failed')],
]);
