<?php

namespace App\Services\Requests;

use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Owner\Data\OwnerRequest;
use Illuminate\Support\Str;

/**
 * The owner's list of the requests on one of his listings (WP-85, "What the owner sees"; BR-API-180): newest first, in
 * the cursor form of the personal lists — `r1.` and the last request's id (ULIDs order by creation); a cursor this
 * list did not give ends it quietly. The listing is read through the caller's owner listings (`404 not_found` for
 * another's). Each request is the owner request object of WP-80: `name` the seeker's first name, his answers to the
 * form (masked, DEC-52), the status and the flags the server computes at read.
 */
final class OwnerRequestList
{
    private const string PREFIX = 'r1.';

    /** @return array{0: list<OwnerRequest>, 1: string|null} the page and the next cursor */
    public function page(User $owner, string $listingId, ?string $cursor, int $limit): array
    {
        $listing = OwnerListing::query()->whereBelongsTo($owner)->findOrFail($listingId, ['id']);
        $after = $cursor === null ? null : self::decode($cursor);

        if ($cursor !== null && $after === null) {
            return [[], null];
        }

        $rows = ContactRequest::query()
            ->where('owner_listing_id', $listing->id)
            ->when($after !== null, fn ($query) => $query->where('id', '<', $after))
            ->orderByDesc('id')
            ->limit($limit + 1)
            ->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();
        $last = $rows->last();

        return [
            array_values($rows->map(fn (ContactRequest $request): OwnerRequest => self::view($request))->all()),
            $more && $last !== null ? self::PREFIX.strtolower($last->id) : null,
        ];
    }

    /** The owner request object of one request, its flags as of now. */
    public static function view(ContactRequest $request): OwnerRequest
    {
        return OwnerRequest::fromArray([
            'id' => $request->id,
            'name' => $request->seeker_first_name,
            'who' => $request->who->value,
            'people' => $request->people,
            'move_in' => $request->move_in,
            'message' => $request->message,
            'status' => $request->status->value,
            'agent_marked' => $request->agent_marked,
            'can_reason' => RequestAnswers::canReason($request),
            'can_undo' => RequestAnswers::canUndo($request),
            'can_late' => RequestAnswers::canLate($request),
        ]);
    }

    private static function decode(string $cursor): ?string
    {
        if (! str_starts_with($cursor, self::PREFIX)) {
            return null;
        }

        $id = substr($cursor, strlen(self::PREFIX));

        return Str::isUlid($id) ? strtolower($id) : null;
    }
}
