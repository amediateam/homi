<?php

namespace App\Services\Requests;

use App\Models\ContactRequest;
use App\Models\User;
use App\Services\Sources\Data\ContactRequestState;

/**
 * The caller's own request per listing number, for the card (WP-85, "The card and the disclosure"; BR-API-186): his
 * latest request on each number, native or relayed (WP-87 stores those in the same table), in the seeker's form —
 * `agent` reads `declined` — with `sent_at` its creation. Another user's request is never read.
 */
final class RequestStates
{
    /**
     * @param  list<int>  $numbers
     * @return array<int, ContactRequestState> number => the caller's latest request on it
     */
    public function forUser(User $user, array $numbers): array
    {
        if ($numbers === []) {
            return [];
        }

        $states = [];
        $rows = ContactRequest::query()
            ->where('seeker_id', $user->getKey())
            ->whereIn('listing_number', array_values(array_unique($numbers)))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['id', 'listing_number', 'status', 'created_at']);

        foreach ($rows as $row) {
            $states[$row->listing_number] ??= new ContactRequestState($row->status->forSeeker(), $row->created_at->utc()->toIso8601String());
        }

        return $states;
    }
}
