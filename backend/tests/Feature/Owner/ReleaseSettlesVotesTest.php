<?php

use App\Enums\ListingSort;
use App\Enums\OwnerHoldReason;
use App\Enums\Personal\ReportReason;
use App\Models\AuthorMark;
use App\Models\ListingMark;
use App\Models\OwnerListing;
use App\Models\User;
use App\Models\VoteDecision;
use App\Services\Listings\ListingPointer;
use App\Services\Owner\OwnerModeration;
use App\Services\Personal\VoteService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Support\NativeListings;

/*
 * WP-70, the review of the owner cabinet: an operator who releases a listing held by votes gives it back to the feed.
 * The votes he judged count no more; new voters can hold the listing again.
 */

const RELEASED_NUMBER = 10000201;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    Storage::fake('public');
    $this->travelTo(CarbonImmutable::parse('2026-12-24 12:00:00', 'UTC'));
    $this->listing = NativeListings::publish(['number' => RELEASED_NUMBER]);
});

/** Reports the listing by `$count` new voters of the greatest weight. */
function newVotes(ReportReason $reason, int $count): void
{
    foreach (User::factory()->count($count)->create(['is_premium' => true, 'has_username' => true, 'has_photo' => true]) as $voter) {
        app(VoteService::class)->report($voter, new ListingPointer(RELEASED_NUMBER, null, null), $reason);
    }
}

/** An operator releases the listing a minute later, and a minute passes. */
function releaseByOperator(): OwnerListing
{
    test()->travel(1)->minutes();
    $listing = app(OwnerModeration::class)->release(test()->listing, 'operator');
    test()->travel(1)->minutes();

    return $listing;
}

it('shows a listing held as let in the feed again once an operator released it', function (): void {
    NativeListings::onLegacy();
    NativeListings::legacyFeed([NativeListings::legacyItem(100201, ListingSort::New, now()->subHour()->getTimestamp())]);
    Sanctum::actingAs(User::factory()->create(), ['app:read']);
    $feed = fn (): array => array_column($this->getJson('/api/v1/listings?city=tashkent&deal=rent_long&sort=new')->assertOk()->json('data'), 'number');

    newVotes(ReportReason::Rented, 3);
    expect($feed())->toBe([100201]);

    releaseByOperator();
    expect($feed())->toBe([RELEASED_NUMBER, 100201]);
});

it('takes the mark off on the release and writes who counted in a released decision', function (): void {
    newVotes(ReportReason::Rented, 3);
    expect(ListingMark::query()->find(RELEASED_NUMBER)?->rented_at)->not->toBeNull();

    releaseByOperator();

    expect(ListingMark::query()->find(RELEASED_NUMBER)?->rented_at)->toBeNull()
        ->and(VoteDecision::query()->orderBy('id')->get()->map->only(['subject', 'reason', 'voters', 'outcome'])->all())->toBe([
            ['subject' => (string) RELEASED_NUMBER, 'reason' => 'rented', 'voters' => 3, 'outcome' => 'marked'],
            ['subject' => (string) RELEASED_NUMBER, 'reason' => 'rented', 'voters' => 3, 'outcome' => 'released'],
        ]);
});

it('counts the votes an operator judged no more, and holds the listing again on enough new ones', function (ReportReason $reason, int $needed, OwnerHoldReason $hold): void {
    newVotes($reason, $needed);
    expect($this->listing->fresh()?->hold_reason)->toBe($hold);
    releaseByOperator();

    newVotes($reason, $needed - 1);
    expect($this->listing->fresh()?->held_at)->toBeNull();

    newVotes($reason, 1);
    expect($this->listing->fresh()?->hold_reason)->toBe($hold);
})->with([
    'let' => [ReportReason::Rented, 3, OwnerHoldReason::VotesRented],
    'fraud' => [ReportReason::Fraud, 2, OwnerHoldReason::VotesFraud],
]);

it('does not count a judged vote again when its voter takes it back and repeats it', function (): void {
    newVotes(ReportReason::Fraud, 2);
    $voter = User::query()->whereHas('listingVotes')->firstOrFail();
    releaseByOperator();
    newVotes(ReportReason::Fraud, 1);
    $pointer = new ListingPointer(RELEASED_NUMBER, null, null);

    app(VoteService::class)->withdraw($voter, $pointer, ReportReason::Fraud);
    app(VoteService::class)->report($voter, $pointer, ReportReason::Fraud);

    expect($this->listing->fresh()?->held_at)->toBeNull();
});

it('settles votes that crossed while the operators held the listing for another reason', function (): void {
    app(OwnerModeration::class)->hold($this->listing, OwnerHoldReason::Moderator, 'operator');
    newVotes(ReportReason::Rented, 3);

    releaseByOperator();

    expect(ListingMark::query()->find(RELEASED_NUMBER)?->rented_at)->toBeNull();
});

it('writes no decision when no votes crossed', function (): void {
    newVotes(ReportReason::Rented, 2);
    app(OwnerModeration::class)->hold($this->listing, OwnerHoldReason::Moderator, 'operator');

    releaseByOperator();

    expect(VoteDecision::query()->count())->toBe(0);
});

it('leaves the realtor mark of the number, which covers every listing with it', function (): void {
    $this->listing->forceFill(['phone_author_key' => 'phone:'.str_repeat('a', 64)])->save();
    newVotes(ReportReason::Agent, 3);
    expect($this->listing->fresh()?->hold_reason)->toBe(OwnerHoldReason::VotesAgent);

    releaseByOperator();

    expect($this->listing->fresh()?->held_at)->toBeNull()
        ->and(AuthorMark::query()->sole()->realtor_marked_at)->not->toBeNull();
});
