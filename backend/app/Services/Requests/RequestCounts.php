<?php

namespace App\Services\Requests;

use App\Enums\ContactRequestStatus;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\User;

/**
 * The request counts of the owner cabinet (WP-85): `owner.pending` of `GET /me` — the `pending` requests on the
 * caller's owner listings, one indexed count (BR-API-179, fix of LB-APP-066) — and the `pending`, `requests` (all) and
 * `given` of an owner listing's `stats` (WP-84's `OwnerStats`).
 */
final class RequestCounts
{
    public function pendingFor(User $owner): int
    {
        return ContactRequest::query()->where('owner_id', $owner->getKey())->where('status', ContactRequestStatus::Pending)->count();
    }

    /** @return array{pending: int, requests: int, given: int} */
    public function forListing(OwnerListing $listing): array
    {
        $counts = ContactRequest::query()
            ->where('owner_listing_id', $listing->id)
            ->selectRaw('count(*) as requests')
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as pending', [ContactRequestStatus::Pending->value])
            ->selectRaw('sum(case when status = ? then 1 else 0 end) as given', [ContactRequestStatus::Given->value])
            ->toBase()
            ->first();

        return [
            'pending' => (int) ($counts->pending ?? 0),
            'requests' => (int) ($counts->requests ?? 0),
            'given' => (int) ($counts->given ?? 0),
        ];
    }
}
