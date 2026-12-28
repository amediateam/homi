<?php

use App\Services\Owner\Data\OwnerListing;
use App\Services\Sources\Stub\FixtureStore;
use App\Services\Sources\Stub\StubOwner;

it('allows photo changes during review until withdrawal, rental or removal', function (array $state, bool $inReview, bool $locked, bool $photosLocked): void {
    $fixtures = new FixtureStore(dirname(__DIR__, 3).'/resources/fixtures/v1');
    $draft = array_column($fixtures->get('owner/list')['items'], null, 'id')[StubOwner::UNTOUCHED_DRAFT];
    $listing = OwnerListing::fromArray([...$draft, ...$state]);

    expect($listing->inReview())->toBe($inReview)
        ->and($listing->locked())->toBe($locked)
        ->and($listing->photosLocked())->toBe($photosLocked);
})->with([
    'review alone' => [['review' => true], true, true, false],
    'review with a hold' => [['status' => 'paused', 'review' => true, 'held' => true], true, true, false],
    'review after refusal' => [['review' => true, 'refused' => true], true, true, false],
    'withdrawn' => [['review' => true, 'withdrawn' => true], false, true, true],
    'let' => [['review' => true, 'status' => 'rented'], false, true, true],
    'removed' => [['review' => true, 'status' => 'removed'], false, true, true],
    'withdrawn without a review' => [['withdrawn' => true], false, true, true],
    'let without a review' => [['status' => 'rented'], false, true, true],
    'removed without a review' => [['status' => 'removed'], false, true, true],
    'refused' => [['refused' => true], false, true, true],
    'held' => [['held' => true], false, true, true],
    'draft' => [[], false, false, false],
]);
