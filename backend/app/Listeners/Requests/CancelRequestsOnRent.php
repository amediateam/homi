<?php

namespace App\Listeners\Requests;

use App\Enums\ContactRequestStatus;
use App\Events\Owner\OwnerListingRented;
use App\Events\Requests\RequestsCancelledByRent;
use App\Models\ContactRequest;
use App\Services\Owner\PersonalWrites;
use Illuminate\Support\Facades\DB;

/**
 * «Сдано» closes the listing's requests (WP-85, BR-API-176): every `pending` request of the let listing becomes
 * `cancelled` with `closed_at`, and one `RequestsCancelledByRent` names them after the commit, for WP-89 to tell the
 * waiting seekers. `given` requests stay `given`. Runs in the owner's request, after the status change committed.
 */
final class CancelRequestsOnRent
{
    public function handle(OwnerListingRented $event): void
    {
        PersonalWrites::run(fn () => DB::transaction(function () use ($event): void {
            $ids = array_values(ContactRequest::query()
                ->where('owner_listing_id', $event->listingId)
                ->where('status', ContactRequestStatus::Pending)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id')
                ->map(fn (mixed $id): string => (string) $id)
                ->all());

            if ($ids === []) {
                return;
            }

            ContactRequest::query()->whereKey($ids)->update([
                'status' => ContactRequestStatus::Cancelled,
                'closed_at' => now(),
                'updated_at' => now(),
            ]);
            $listing = $event->listingId;
            DB::afterCommit(fn () => RequestsCancelledByRent::dispatch($listing, $ids));
        }));
    }
}
