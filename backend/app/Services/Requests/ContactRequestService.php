<?php

namespace App\Services\Requests;

use App\Enums\ContactMode;
use App\Enums\ContactRequestStatus;
use App\Events\Requests\ContactRequested;
use App\Exceptions\Radar\NoChat;
use App\Exceptions\Requests\ContactOpen;
use App\Exceptions\Requests\OwnListing;
use App\Exceptions\Requests\RequestClosed;
use App\Exceptions\Requests\RequestsBlocked;
use App\Exceptions\Sources\SourceNotFound;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\RequestBlock;
use App\Models\User;
use App\Services\Listings\TakedownListingSource;
use App\Services\Owner\PersonalWrites;
use App\Services\Radar\ChatReachability;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * A seeker's contact request on a native owner listing (WP-85, "Creating a request"; BR-API-183 … BR-API-186). In this
 * order, before anything is written:
 *
 * 1. the owner listing by number, none — or one HOMI took down (WP-57, G12) — `404 not_found`;
 * 2. the caller's own listing: `409 own_listing`; then, while `owner.public` is off (WP-86), `404 not_found` as for an
 *    unknown number;
 * 3. (the spec's step 5) the caller's request on it that is not `expired`: its status in the seeker's form, `200`
 *    (DEV-060: after `expired` a new request is allowed, after `declined` none) — before the listing's state, so a
 *    repeat always answers the current status (the acceptance checklist): `cancelled` on a let flat, `declined` on
 *    the listing an owner marked him on (DEC-85 closes the owner's *other* listings);
 * 4. (the spec's step 4, before its step 3) held, withdrawn, purged or never published (`OwnerListing::known()`): `404
 *    not_found` as for an unknown number, so a walk of the sequential numbers tells nothing; not `active`, or it took
 *    `owner.limits.requests.per_listing_day` new requests this Tashkent day, or its owner closed his flats to the
 *    caller (`owner_seeker_blocks`, DEC-85): `409 request_closed`, never why — so the contact mode of a listing that
 *    is not in the feed is not told either;
 * 5. `contact_mode: phone`: `409 contact_open`;
 * 6. `request_blocks`: `403 requests_blocked`;
 * 7. `RequestLimiter::check()`: `429 rate_limited`;
 * 8. the bot cannot write to the seeker (WP-45): `409 no_chat`, because the owner's answer reaches him only there;
 * 9. `SeekerFirstName`: the launch data verified, the name read; a failure is `422` naming `init_data`;
 * 10. one transaction under the seeker's lock (an advisory lock on PostgreSQL, which also orders his requests on other
 *     listings, so his limits hold under concurrency), then the owner's and the seeker's account rows `FOR KEY SHARE`
 *     (the lock the new row's foreign keys take anyway, taken first because the cabinet locks an account before its
 *     listing — `OwnerPublisher`, `PhoneWindow`, the erasure — so a phone request of the owner cannot deadlock with
 *     the request), then the listing's row lock (which `OwnerStatuses` takes for
 *     «Сдано», so a let flat cancels every request it took, and which orders the requests of different seekers, so
 *     the per-listing cap is exact): steps 3 … 7 again, fresh; the `pending` row, expiring after
 *     `owner.requests.expire_hours`; `RequestLimiter::hit()`; after commit `ContactRequested`. `201 {status: pending}`.
 *
 * The write runs through `PersonalWrites`; the partial unique index (`seeker_id`, `listing_number`) of the open
 * requests backs step 3.
 */
final readonly class ContactRequestService
{
    public function __construct(
        private RequestLimiter $limiter,
        private ChatReachability $chat,
        private SeekerFirstName $names,
    ) {}

    /**
     * The request, or its refusal in the order above: `SourceNotFound`, `OwnListing`, `SourceNotFound`, `RequestClosed`,
     * `ContactOpen`, `RequestsBlocked`, `RequestLimitReached`, `SourceUnavailable` (the limits cannot be read), `NoChat` or a
     * `ValidationException` naming `init_data`. These are not `@throws` tags, which the OpenAPI export would read as
     * answers of the method; the contract of WP-80 lists them.
     */
    public function create(User $seeker, int $number, RequestForm $form, #[\SensitiveParameter] string $initData): ContactRequestResult
    {
        TakedownListingSource::requireVisible($number);
        $listing = OwnerListing::query()->where('number', $number)->first() ?? throw self::notFound();

        if ($listing->user_id === $seeker->getKey()) {
            throw new OwnListing;
        }

        if (! Config::boolean('owner.public')) {
            throw self::notFound();
        }

        $open = $this->open($seeker, $number);

        if ($open !== null) {
            return new ContactRequestResult($open->status->forSeeker(), false);
        }

        $this->refuseClosed($listing, $seeker);
        $this->limiter->check($seeker);

        if (! $this->chat->canWrite($seeker)) {
            throw new NoChat;
        }

        $name = $this->names->from($initData, $seeker);

        $result = PersonalWrites::run(fn (): ContactRequestResult => DB::transaction(function () use ($seeker, $listing, $number, $form, $name): ContactRequestResult {
            self::lockSeeker($seeker);
            User::query()->whereKey([$listing->user_id, $seeker->getKey()])->orderBy('id')->lock('for key share')->get(['id']);
            $listing = OwnerListing::query()->whereKey($listing->id)->lockForUpdate()->first() ?? throw self::notFound();
            $open = $this->open($seeker, $number);

            if ($open !== null) {
                return new ContactRequestResult($open->status->forSeeker(), false);
            }

            $this->refuseClosed($listing, $seeker);
            $this->limiter->check($seeker, fresh: true);

            $request = ContactRequest::query()->create([
                'owner_listing_id' => $listing->id,
                'listing_number' => $number,
                'seeker_id' => $seeker->getKey(),
                'owner_id' => $listing->user_id,
                'who' => $form->who,
                'people' => $form->people,
                'move_in' => $form->moveIn,
                'message' => $form->message,
                'seeker_first_name' => $name,
                'status' => ContactRequestStatus::Pending,
                'expires_at' => CarbonImmutable::now()->addHours(max(1, Config::integer('owner.requests.expire_hours'))),
                'consent_version' => Config::string('owner.consent_version'),
            ]);
            $id = $request->id;
            DB::afterCommit(fn () => ContactRequested::dispatch($id));

            return new ContactRequestResult(ContactRequestStatus::Pending, true);
        }));

        if ($result->created) {
            $this->limiter->hit($seeker);
        }

        return $result;
    }

    /** The caller's open request on the number: any but `expired`, the newest. */
    private function open(User $seeker, int $number): ?ContactRequest
    {
        return ContactRequest::query()
            ->where('seeker_id', $seeker->getKey())
            ->where('listing_number', $number)
            ->where('status', '!=', ContactRequestStatus::Expired)
            ->latest()
            ->first(['id', 'status']);
    }

    /**
     * Steps 4 … 6: `SourceNotFound` for a listing no stranger may know of, `RequestClosed` for one that takes no new
     * request from the caller, `ContactOpen` for a `phone`-mode one, `RequestsBlocked` for a caller under the global
     * block.
     */
    private function refuseClosed(OwnerListing $listing, User $seeker): void
    {
        if (! $listing->known()) {
            throw self::notFound();
        }

        if (! $listing->listed() || $this->listingFull($listing) || $this->blockedByOwner($listing, $seeker)) {
            throw new RequestClosed;
        }

        if ($listing->contact_mode === ContactMode::Phone) {
            throw new ContactOpen;
        }

        if (RequestBlock::query()->whereKey($seeker->getKey())->exists()) {
            throw new RequestsBlocked;
        }
    }

    /** The one answer for an unknown number and for a listing the caller must not learn of. */
    private static function notFound(): SourceNotFound
    {
        return new SourceNotFound('Listing not found.');
    }

    private function blockedByOwner(OwnerListing $listing, User $seeker): bool
    {
        return ErasedSeekerLimits::closedBy($listing->user_id, $seeker);
    }

    /** Whether the listing took its new requests of this Tashkent day. */
    private function listingFull(OwnerListing $listing): bool
    {
        $midnight = CarbonImmutable::now(RequestLimiter::TIMEZONE)->startOfDay()->utc();

        return ContactRequest::query()
            ->where('owner_listing_id', $listing->id)
            ->where('created_at', '>=', $midnight)
            ->count() >= max(1, Config::integer('owner.limits.requests.per_listing_day'));
    }

    /** Orders the request writes of one seeker (PostgreSQL; SQLite has one writer at a time). */
    private static function lockSeeker(User $seeker): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 85))', ['requests:seeker:'.$seeker->getKey()]);
        }
    }
}
