<?php

namespace App\Listeners\Owner;

use App\Enums\OwnerHoldReason;
use App\Events\Personal\VoteThresholdCrossed;
use App\Models\OwnerListing;
use App\Services\Listings\ListingNumber;
use App\Services\Owner\OwnerModeration;

/**
 * Holds a native listing whose votes crossed a threshold (WP-84 part B, "Moderation"): `votes_rented`, `votes_agent`
 * or `votes_fraud`, with the voters and the weight in `owner_check_results` and `OwnerListingHeld`. It never
 * withdraws: the operators decide. A legacy number is not HOMI's to hold; WP-44's `author_marks` row of an `agent`
 * crossing holds the author's next native publish by itself.
 */
final class HoldOwnerListingByVotes
{
    public function __construct(private readonly OwnerModeration $moderation) {}

    public function handle(VoteThresholdCrossed $event): void
    {
        $reason = match ($event->kind) {
            'rented' => OwnerHoldReason::VotesRented,
            'agent' => OwnerHoldReason::VotesAgent,
            'fraud' => OwnerHoldReason::VotesFraud,
            default => null,
        };

        if ($reason === null || ! ListingNumber::isNative($event->number)) {
            return;
        }

        $listing = OwnerListing::query()->where('number', $event->number)->first();

        if ($listing !== null) {
            $this->moderation->hold($listing, $reason, 'system', ['voters' => $event->voters, 'weight' => $event->weight]);
        }
    }
}
