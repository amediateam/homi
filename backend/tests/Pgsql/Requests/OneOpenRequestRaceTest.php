<?php

use App\Models\ContactRequest;
use App\Models\User;
use Tests\Support\RequestFixtures;
use Tests\Support\RequestRace;

/*
 * WP-85, "Creating a request" step 10: a seeker's requests are written one at a time under an advisory lock, and the
 * partial unique index backs it, so two concurrent requests of one seeker on one listing create one row, and his limits
 * hold when he asks for two listings at once; the listing's row lock orders the requests of different seekers, so its
 * daily cap is exact. Each child signs nothing itself: the parent gives it a launch value; the
 * child fakes the queue and the event, and holds its write open for 0.7 s inside the transaction so that the children
 * overlap.
 */

/**
 * @param  array<string, mixed>  $config
 * @return Closure(): array{0: string, 1: string} a child's request
 */
function raceRequest(int $seekerId, int $number, string $initData, array $config = []): Closure
{
    return static function () use ($seekerId, $number, $initData, $config): array {
        return RequestRace::attempt($seekerId, $number, $initData, $config);
    };
}

it('creates one row for two concurrent requests of one seeker on one listing: one created, the other finds the pending request', function (): void {
    $seeker = RequestFixtures::seeker();
    RequestFixtures::listing(['number' => 10000001]);
    $init = RequestFixtures::initData($seeker, at: time());

    $answers = concurrently([raceRequest($seeker->id, 10000001, $init), raceRequest($seeker->id, 10000001, $init)]);
    sort($answers);

    expect($answers)->toBe([['created', 'pending'], ['found', 'pending']])
        ->and(ContactRequest::query()->count())->toBe(1)
        ->and(ContactRequest::query()->sole()->only(['seeker_id', 'listing_number', 'seeker_first_name']))->toBe(['seeker_id' => $seeker->id, 'listing_number' => 10000001, 'seeker_first_name' => 'Dilnoza']);
});

it('creates one row for four concurrent requests', function (): void {
    $seeker = RequestFixtures::seeker();
    RequestFixtures::listing(['number' => 10000001]);
    $init = RequestFixtures::initData($seeker, at: time());

    $answers = concurrently(array_fill(0, 4, raceRequest($seeker->id, 10000001, $init)));
    $kinds = array_count_values(array_column($answers, 0));

    expect($kinds)->toEqual(['created' => 1, 'found' => 3])
        ->and(array_unique(array_column($answers, 1)))->toBe(['pending'])
        ->and(ContactRequest::query()->count())->toBe(1);
});

it('lets two seekers ask for the same listing at once: two rows', function (): void {
    $first = RequestFixtures::seeker();
    $second = User::factory()->telegram()->create(['bot_chat_state' => 'active']);
    RequestFixtures::listing(['number' => 10000001]);

    $answers = concurrently([
        raceRequest($first->id, 10000001, RequestFixtures::initData($first, at: time())),
        raceRequest($second->id, 10000001, RequestFixtures::initData($second, at: time())),
    ]);

    expect($answers)->toBe([['created', 'pending'], ['created', 'pending']])
        ->and(ContactRequest::query()->count())->toBe(2);
});

it('keeps a seeker\'s burst limit under concurrency: with two requests made, one of two concurrent requests on other listings is created and one refused', function (): void {
    $seeker = RequestFixtures::seeker();
    ContactRequest::factory()->create(['seeker_id' => $seeker->id, 'created_at' => now()->subMinutes(5)]);
    ContactRequest::factory()->create(['seeker_id' => $seeker->id, 'created_at' => now()->subMinutes(4)]);
    RequestFixtures::listing(['number' => 10000001]);
    RequestFixtures::listing(['number' => 10000002]);
    $init = RequestFixtures::initData($seeker, at: time());

    $answers = concurrently([raceRequest($seeker->id, 10000001, $init), raceRequest($seeker->id, 10000002, $init)]);
    $kinds = array_column($answers, 0);
    sort($kinds);

    expect($kinds)->toBe(['created', 'limit'])
        ->and(ContactRequest::query()->where('seeker_id', $seeker->id)->count())->toBe(3);
});

it('keeps the per-listing cap exact under concurrency: the listing row orders the requests of different seekers', function (): void {
    $listing = RequestFixtures::listing(['number' => 10000001]);
    ContactRequest::factory()->on($listing)->create(['created_at' => now()]);
    $seekers = [RequestFixtures::stranger(), RequestFixtures::stranger(), RequestFixtures::stranger()];

    $answers = concurrently(array_map(
        fn (User $seeker): Closure => raceRequest($seeker->id, 10000001, RequestFixtures::initData($seeker, at: time()), ['owner.limits.requests.per_listing_day' => 2]),
        $seekers,
    ));

    expect(array_count_values(array_column($answers, 0)))->toEqual(['created' => 1, 'closed' => 2])
        ->and(ContactRequest::query()->where('owner_listing_id', $listing->id)->count())->toBe(2);
});
