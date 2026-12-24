<?php

namespace App\Services\Requests;

use App\Enums\ContactRequestStatus;
use App\Enums\OwnerListingStatus;
use App\Enums\OwnerRequestAction;
use App\Events\Requests\RequestAnswered;
use App\Events\Requests\RequestsCancelledByRent;
use App\Exceptions\Requests\RequestAnswerClosed;
use App\Jobs\Requests\FinalizeDecline;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\OwnerSeekerBlock;
use App\Models\User;
use App\Services\Owner\PersonalWrites;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The owner's answers to a request (WP-85, "The owner's answers"; BR-API-180, BR-API-181, BR-APP-090). The locks follow
 * the cabinet's one order: the owner's and the seeker's account rows `FOR KEY SHARE`, by id (the lock a realtor mark's
 * `owner_seeker_blocks` row takes anyway through its foreign keys; `access:block`, `owner:release`, `owner:restore`, a
 * publish and an erasure lock an account before its listings), then a shared lock on the owner listing's row, then a
 * lock on the request's row — accounts, listing, request, the order of a new request and of the erasure, and of «Сдано»
 * from the listing on — so an answer and «Сдано» take turns:
 *
 * | Action | Allowed when | Result |
 * | `give` | `pending` | `given`; the undo window (`owner.requests.undo_minutes`) and the late window (`late_days`) open |
 * | `decline` | `pending` | `declined`; the undo window opens; `FinalizeDecline` runs when it closes |
 * | `reason_found` | `declined` without a reason | `reason: found`; still `declined` |
 * | `reason_agent` | `pending`, or `declined` without a reason | `agent`, `reason: agent`, `agent_marked`; the owner's block |
 * | `late` | `given` within the late window | `agent`, `reason: late`, `agent_marked`; the owner's block |
 * | `undo` | within the undo window | the previous answer (`pending`); reason and windows cleared |
 *
 * A realtor mark (`reason_agent`, `late`) is final: it closes the undo window, and its `owner_seeker_blocks` row
 * closes the owner's flats to the seeker (DEC-85). A `reason_agent` straight from `pending` refuses after the same
 * `undo_minutes` as a decline (`FinalizeDecline` delayed), so the timing of the refusal does not tell the seeker why.
 * An `undo` back to `pending` on a listing that was let meanwhile ends `cancelled`, as «Сдано» would have left it, with
 * `RequestsCancelledByRent` after commit. Anything else — and a request that changed since the owner's list was read — is
 * `409 request_answer_closed`. The request is read through the caller's owner listings, so another owner's id is
 * `404 not_found`. `RequestAnswered` is dispatched after commit for every action. Answers work while the cabinet's
 * switch is off (DEC-81). When a new mark makes three owners who marked one seeker within 30 days, one warning is
 * logged with his user id (an input of WP-70's monitoring; the marks an erasure of his account carried over count,
 * DEC-125); nothing blocks him by itself.
 */
final readonly class RequestAnswers
{
    /**
     * The answered request; `RequestAnswerClosed` for an action the table does not allow, `ModelNotFoundException` for
     * a request not on the owner's listings (not `@throws` tags, which the OpenAPI export would read as answers).
     */
    public function answer(User $owner, string $requestId, OwnerRequestAction $action): ContactRequest
    {
        $request = PersonalWrites::run(fn (): ContactRequest => DB::transaction(function () use ($owner, $requestId, $action): ContactRequest {
            $found = ContactRequest::query()
                ->whereKey($requestId)
                ->whereIn('owner_listing_id', OwnerListing::query()->whereBelongsTo($owner)->select('id'))
                ->firstOrFail(['owner_listing_id', 'owner_id', 'seeker_id']);
            $listingId = $found->owner_listing_id;
            User::query()->whereKey([$found->owner_id, $found->seeker_id])->orderBy('id')->lock('for key share')->get(['id']);
            $listing = OwnerListing::query()->whereKey($listingId)->sharedLock()->firstOrFail(['id', 'status']);
            $request = ContactRequest::query()->whereKey($requestId)->where('owner_listing_id', $listingId)->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::now();

            match ($action) {
                OwnerRequestAction::Give => $this->give($request, $now),
                OwnerRequestAction::Decline => $this->decline($request, $now),
                OwnerRequestAction::ReasonFound => $this->reasonFound($request),
                OwnerRequestAction::ReasonAgent => $this->mark($request, $now, ContactRequest::REASON_AGENT),
                OwnerRequestAction::Late => $this->mark($request, $now, ContactRequest::REASON_LATE),
                OwnerRequestAction::Undo => $this->undo($request, $now, $listing->status),
            };

            $request->save();
            $id = $request->id;
            DB::afterCommit(fn () => RequestAnswered::dispatch($id, $action));

            return $request;
        }));

        return $request;
    }

    /** Whether `undo` is still possible. */
    public static function canUndo(ContactRequest $request): bool
    {
        return $request->undo_until !== null && $request->previous_status !== null && CarbonImmutable::now()->lessThan($request->undo_until);
    }

    /** Whether a reason may still be given to a decline. */
    public static function canReason(ContactRequest $request): bool
    {
        return $request->status === ContactRequestStatus::Declined && $request->reason === null;
    }

    /** Whether «Опоздал» is still possible. */
    public static function canLate(ContactRequest $request): bool
    {
        return $request->status === ContactRequestStatus::Given && $request->late_until !== null && CarbonImmutable::now()->lessThan($request->late_until);
    }

    private function give(ContactRequest $request, CarbonImmutable $now): void
    {
        self::require($request->status === ContactRequestStatus::Pending);

        $request->forceFill([
            'status' => ContactRequestStatus::Given,
            'previous_status' => ContactRequestStatus::Pending,
            'answered_at' => $now,
            'undo_until' => $now->addMinutes(self::undoMinutes()),
            'late_until' => $now->addDays(max(1, Config::integer('owner.requests.late_days'))),
        ]);
    }

    private function decline(ContactRequest $request, CarbonImmutable $now): void
    {
        self::require($request->status === ContactRequestStatus::Pending);

        $until = $now->addMinutes(self::undoMinutes());
        $request->forceFill([
            'status' => ContactRequestStatus::Declined,
            'previous_status' => ContactRequestStatus::Pending,
            'answered_at' => $now,
            'undo_until' => $until,
        ]);
        $id = $request->id;
        $answeredAt = $now->getTimestamp();
        DB::afterCommit(fn () => FinalizeDecline::dispatch($id, $answeredAt)->delay($until));
    }

    private function reasonFound(ContactRequest $request): void
    {
        self::require(self::canReason($request));

        $request->forceFill(['reason' => ContactRequest::REASON_FOUND]);
    }

    /** `reason_agent` (from `pending` or a decline without a reason) or `late` (from `given` in its window). */
    private function mark(ContactRequest $request, CarbonImmutable $now, string $reason): void
    {
        $pending = $request->status === ContactRequestStatus::Pending;
        self::require($reason === ContactRequest::REASON_LATE ? self::canLate($request) : ($pending || self::canReason($request)));

        $request->forceFill([
            'status' => ContactRequestStatus::Agent,
            'reason' => $reason,
            'agent_marked' => true,
            'answered_at' => $request->answered_at ?? $now,
            'undo_until' => null,
            'previous_status' => null,
        ]);

        $added = OwnerSeekerBlock::query()->insertOrIgnore([
            'owner_id' => $request->owner_id,
            'seeker_id' => $request->seeker_id,
            'reason' => $reason,
            'created_at' => $now,
        ]);

        if ($pending) {
            $id = $request->id;
            $answeredAt = $now->getTimestamp();
            $until = $now->addMinutes(self::undoMinutes());
            DB::afterCommit(fn () => FinalizeDecline::dispatch($id, $answeredAt)->delay($until));
        }

        if ($added > 0) {
            $seeker = $request->seeker_id;
            DB::afterCommit(fn () => self::alertIfMarkedByMany($seeker, $now));
        }
    }

    private function undo(ContactRequest $request, CarbonImmutable $now, OwnerListingStatus $listingStatus): void
    {
        self::require(self::canUndo($request) && $request->status !== ContactRequestStatus::Agent);

        $request->forceFill([
            'status' => $request->previous_status ?? ContactRequestStatus::Pending,
            'previous_status' => null,
            'reason' => null,
            'answered_at' => null,
            'undo_until' => null,
            'late_until' => null,
            'refusal_sent_at' => null,
        ]);

        if ($request->status === ContactRequestStatus::Pending && $listingStatus === OwnerListingStatus::Rented) {
            $request->forceFill(['status' => ContactRequestStatus::Cancelled, 'closed_at' => $now]);
            $listing = $request->owner_listing_id;
            $id = $request->id;
            DB::afterCommit(fn () => RequestsCancelledByRent::dispatch($listing, [$id]));
        }
    }

    /**
     * One warning when the seeker's marks reach `owner.requests.agent_alert.owners` owners within its days, the marks an
     * erasure of his account carried over included (DEC-125, `SeekerMarks`). A returning seeker whose carried marks
     * alone reach the threshold is warned of at his first new mark, so the warning names his new id. It runs after the
     * answer's commit and is monitoring only: a read that fails is one warning line, never the owner's error, and the
     * answer's own events still go. Two marks committed at the same moment can both miss or both meet the threshold
     * (the counts are read after each commit, without a lock): a warning may then be logged twice or not at all.
     */
    private static function alertIfMarkedByMany(int $seekerId, CarbonImmutable $now): void
    {
        try {
            $owners = max(1, Config::integer('owner.requests.agent_alert.owners'));
            $live = SeekerMarks::live($seekerId, $now);
            $carried = SeekerMarks::carried($seekerId, $now);
        } catch (Throwable $failure) {
            Log::warning('The several-owners warning could not be checked.', ['user_id' => $seekerId, 'exception' => $failure::class]);

            return;
        }

        $marked = $live + $carried;

        if ($marked === $owners || ($carried > 0 && $live === 1 && $marked > $owners)) {
            Log::warning('A seeker was marked a realtor or late by several owners.', ['user_id' => $seekerId, 'owners' => $marked, 'carried' => $carried]);
        }
    }

    private static function undoMinutes(): int
    {
        return max(1, Config::integer('owner.requests.undo_minutes'));
    }

    /** Refuses with `RequestAnswerClosed` unless the action is allowed. */
    private static function require(bool $allowed): void
    {
        if (! $allowed) {
            throw new RequestAnswerClosed;
        }
    }
}
