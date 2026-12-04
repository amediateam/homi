<?php

use App\Enums\OwnerHoldReason;
use App\Enums\OwnerListingStatus;
use App\Enums\Personal\ReportReason;
use App\Events\Owner\OwnerListingHeld;
use App\Events\Owner\OwnerListingWithdrawn;
use App\Events\Personal\VoteThresholdCrossed;
use App\Models\OwnerCheckResult;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Listings\ListingPointer;
use App\Services\Personal\VoteService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/*
 * WP-84 part B, "Moderation": a vote threshold of WP-44 crossed on a native number holds the owner listing
 * (`votes_fraud`, `votes_rented`, `votes_agent`) with the counts, once; it never withdraws, and a legacy number is
 * not HOMI's to hold.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Event::fake([OwnerListingHeld::class, OwnerListingWithdrawn::class]);
});

/** Reports `$number` for the reason by `$count` heaviest voters (weight 2.00 each). */
function reportNative(int $number, ReportReason $reason, int $count): void
{
    foreach (User::factory()->count($count)->create(['is_premium' => true, 'has_username' => true, 'has_photo' => true]) as $voter) {
        app(VoteService::class)->report($voter, new ListingPointer($number, null, null), $reason);
    }
}

it('holds a native listing once when its fraud votes cross, with the voters and the weight', function (): void {
    $listing = OwnerListing::factory()->active()->create(['number' => 10000001]);

    reportNative(10000001, ReportReason::Fraud, 2);
    reportNative(10000001, ReportReason::Fraud, 1);

    $stored = $listing->fresh();
    expect($stored?->held_at)->not->toBeNull()
        ->and($stored?->hold_reason)->toBe(OwnerHoldReason::VotesFraud)
        ->and($stored?->status)->toBe(OwnerListingStatus::Active)
        ->and($stored?->withdrawn_at)->toBeNull()
        ->and(OwnerCheckResult::query()->sole()->only(['signal', 'counts']))->toBe(['signal' => 'votes_fraud', 'counts' => ['voters' => 2, 'weight' => 4]]);
    Event::assertDispatchedTimes(OwnerListingHeld::class, 1);
    Event::assertDispatched(OwnerListingWithdrawn::class, fn (OwnerListingWithdrawn $e): bool => $e->reason === 'held');
});

it('holds a native listing whose rented votes cross', function (): void {
    $listing = OwnerListing::factory()->active()->create(['number' => 10000001]);

    reportNative(10000001, ReportReason::Rented, 3);

    expect($listing->fresh()?->hold_reason)->toBe(OwnerHoldReason::VotesRented);
});

it('raises the crossing once, upwards, and holds nothing for a legacy number', function (): void {
    $native = OwnerListing::factory()->active()->create(['number' => 10000001]);
    $crossings = [];
    Event::listen(VoteThresholdCrossed::class, function (VoteThresholdCrossed $event) use (&$crossings): void {
        $crossings[] = [$event->number, $event->kind, $event->voters];
    });

    reportNative(100012, ReportReason::Rented, 4);

    expect($crossings)->toBe([[100012, 'rented', 3]])
        ->and($native->fresh()?->held_at)->toBeNull()
        ->and(OwnerCheckResult::query()->count())->toBe(0);
});
