<?php

namespace App\Services\Owner;

use App\Enums\AccessReason;
use App\Enums\OwnerHoldReason;
use App\Enums\OwnerListingStatus;
use App\Enums\OwnerRejectReason;
use App\Events\Owner\OwnerListingHeld;
use App\Events\Owner\OwnerListingPublished;
use App\Exceptions\AccessDenied;
use App\Exceptions\Owner\OwnerLimitReached;
use App\Exceptions\Owner\OwnerListingLocked;
use App\Exceptions\Owner\OwnerPhoneRequired;
use App\Exceptions\Owner\OwnerRejected;
use App\Exceptions\Sources\SourceUnavailable;
use App\Jobs\Owner\WritePublicPhotos;
use App\Models\OwnerCheckResult;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Access\AccessGate;
use App\Services\Owner\Contracts\PlaceLookup;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The publish of an owner listing (WP-84 part B, "Publish and checks"), in this order: a blocked owner →
 * `AccessDenied` (a block written after the request passed the gate); a locked listing →
 * `OwnerListingLocked`, a rejected one → `OwnerRejected`; the missing parts → `422` naming `city`, `place`, `rooms`,
 * `price` (an implausible rent is a missing price, DEC-119) and `photos`; no confirmed number → `OwnerPhoneRequired`;
 * the account limit, then the number's limit → `OwnerLimitReached`; the point check (`errors.point`); an `active` or
 * `paused` listing is answered unchanged (DEC-80); the deny list rejects (`OwnerRejected`, `denied`); then the number
 * from the sequence, and either the feed (`active`, `published_at`, the public copies, `OwnerListingPublished` `first`)
 * or, with the realtor signal, a hold (`paused`, `check_agent`, the counts in `owner_check_results`,
 * `OwnerListingHeld`), both after the commit. A listing without a shown point gets one; without `SHOWN_POINT_SECRET`
 * outside `local`/`testing` the publish answers `503 source_unavailable`.
 */
final class OwnerPublisher
{
    public function __construct(
        private readonly OwnerChecks $checks,
        private readonly PlaceLookup $places,
        private readonly NativeNumbers $numbers,
        private readonly OwnerModeration $moderation,
        private readonly AccessGate $access,
    ) {}

    public function publish(OwnerListing $listing): OwnerListing
    {
        $published = PersonalWrites::run(fn (): OwnerListing => DB::transaction(fn (): OwnerListing => $this->publishLocked($listing)));

        if ($published->status === OwnerListingStatus::Rejected) {
            throw new OwnerRejected(($published->reject_reason ?? OwnerRejectReason::Denied)->value);
        }

        return $published;
    }

    /**
     * The publish inside its transaction; a rejection by the deny list is committed and answered by the caller. The
     * locks follow the cabinet's one order — the number's key (`OwnerChecks::lockPhone()`), the account's row (as a new
     * draft and the erasure take it), then the listing — so two publishes of one account or of one number take their
     * limits one after the other, and a publish and `owner:deny-phone` of one number cannot pass each other. A key that
     * changed before the row lock was confirmed and committed already, so its lock is free to take.
     */
    private function publishLocked(OwnerListing $listing): OwnerListing
    {
        $key = OwnerListing::query()->whereKey($listing->getKey())->value('phone_author_key');
        $key = is_string($key) ? $key : null;
        $this->checks->lockPhone($key);
        $owner = User::query()->whereKey($listing->user_id)->lockForUpdate()->first();

        // A block written since the request passed the gate: its holds waited for this lock or are committed already.
        if ($owner !== null && $this->access->isBlocked($owner)) {
            throw new AccessDenied(AccessReason::Blocked);
        }

        $locked = OwnerListing::query()->whereKey($listing->getKey())->lockForUpdate()->firstOrFail();

        if ($locked->locked()) {
            throw new OwnerListingLocked;
        }

        if ($locked->status === OwnerListingStatus::Rejected) {
            throw new OwnerRejected(($locked->reject_reason ?? OwnerRejectReason::Denied)->value);
        }

        $this->assertComplete($locked);

        if (! $locked->hasPhone()) {
            throw new OwnerPhoneRequired;
        }

        if ($locked->phone_author_key !== $key) {
            $this->checks->lockPhone($locked->phone_author_key);
        }

        $this->assertLimits($locked);

        if ($locked->location === null || $locked->city === null || ! $this->places->loaded() || ! $this->places->inside($locked->location, $locked->city)) {
            throw ValidationException::withMessages(['point' => 'The point must lie inside the country and the city.']);
        }

        if ($locked->status !== OwnerListingStatus::Draft) {
            return $locked;
        }

        if ($this->checks->denied($locked)) {
            $locked->forceFill(['status' => OwnerListingStatus::Rejected, 'reject_reason' => OwnerRejectReason::Denied])->save();

            return $locked;
        }

        if ($locked->shown_location === null) {
            $locked->shown_location = ShownPoint::available() ? ShownPoint::for($locked->user_id, $locked->location) : throw new SourceUnavailable;
        }

        $signal = $this->checks->agentSignal($locked);
        $locked->number = $this->numbers->next();

        if ($signal !== null) {
            $locked->forceFill(['status' => OwnerListingStatus::Paused, 'held_at' => now(), 'hold_reason' => OwnerHoldReason::CheckAgent])->save();
            OwnerCheckResult::query()->create([
                'owner_listing_id' => $locked->id,
                'signal' => OwnerHoldReason::CheckAgent->value,
                'counts' => $signal,
                'rule_version' => Config::string('owner.checks.rule_version'),
            ]);
            [$id, $number] = [$locked->id, $locked->number];
            $this->moderation->record($id, 'hold', OwnerHoldReason::CheckAgent->value, 'system');
            DB::afterCommit(fn () => OwnerListingHeld::dispatch($id, $number, OwnerHoldReason::CheckAgent->value));

            return $locked;
        }

        $locked->forceFill(['status' => OwnerListingStatus::Active, 'published_at' => now()])->save();
        WritePublicPhotos::dispatch($locked->id);
        [$id, $number] = [$locked->id, $locked->number];
        DB::afterCommit(fn () => OwnerListingPublished::dispatch($id, $number, 'first'));

        return $locked;

    }

    /** The parts a listing needs before it is published; each missing one is named. */
    private function assertComplete(OwnerListing $listing): void
    {
        $missing = [];

        if ($listing->city === null) {
            $missing['city'] = 'The city is missing.';
        }

        if ($listing->location === null) {
            $missing['place'] = 'The place is missing.';
        }

        if (! $listing->room && $listing->rooms === null) {
            $missing['rooms'] = 'The rooms are missing.';
        }

        if (! OwnerListingService::plausible($listing->price, $listing->currency)) {
            $missing['price'] = 'The monthly rent is missing or not plausible.';
        }

        if (! $listing->photos()->exists()) {
            $missing['photos'] = 'At least one photo is needed.';
        }

        if ($missing !== []) {
            throw ValidationException::withMessages($missing);
        }
    }

    /** The account's limit (this listing aside), then the number's limit. */
    private function assertLimits(OwnerListing $listing): void
    {
        $limit = Config::integer('owner.limits.listings');
        $counted = OwnerListing::query()->where('user_id', $listing->user_id)->whereKeyNot($listing->getKey())
            ->whereIn('status', OwnerListing::COUNTED)->whereNull('withdrawn_at')->count();

        if ($listing->status === OwnerListingStatus::Draft && $counted >= $limit) {
            throw new OwnerLimitReached('account', $limit);
        }

        if ($listing->status === OwnerListingStatus::Draft && $this->checks->limitReached($listing)) {
            throw new OwnerLimitReached('phone', $limit);
        }
    }
}
