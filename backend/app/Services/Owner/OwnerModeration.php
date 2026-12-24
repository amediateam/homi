<?php

namespace App\Services\Owner;

use App\Enums\OwnerHoldReason;
use App\Enums\OwnerListingStatus;
use App\Enums\OwnerRejectReason;
use App\Enums\RedactionCause;
use App\Events\Owner\OwnerListingHeld;
use App\Events\Owner\OwnerListingPublished;
use App\Events\Owner\OwnerListingWithdrawn;
use App\Jobs\Owner\WritePublicPhotos;
use App\Models\ListingMark;
use App\Models\OperatorAction;
use App\Models\OwnerCheckResult;
use App\Models\OwnerListing;
use App\Models\OwnerModerationAction;
use App\Models\OwnerPhoneDenial;
use App\Models\User;
use App\Services\Access\AccessGate;
use App\Services\Listings\PhoneMasker;
use App\Services\Listings\TakedownMarks;
use App\Services\Notices\OwnerNoticeRedactor;
use App\Services\Personal\VoteService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * The moderation of owner listings (WP-84 part B, "Moderation"): one service for the commands, WP-89's «Снять», the
 * votes listener and the publish. Every step writes an `owner_moderation_actions` row (who, and the system user) and a
 * log line with the listing id and action.
 *
 * - `hold()` — a listed or paused listing (not withdrawn, not let or removed) gets `held_at` and `hold_reason`; its status
 *   stays as it was, so the release knows where it returns; it leaves the feed, its public copies go, and
 *   `OwnerListingWithdrawn` (`held`) follows; an automatic hold (`counts` given) also writes `owner_check_results`
 *   and raises `OwnerListingHeld`. A listing already held stays as it is.
 * - `holdAccount()` — every listing of a blocked user that is still public or paused goes on hold (`moderator`), and his
 *   open phone windows close, in one transaction (`access:block`).
 * - `release()` — a held listing: the hold is cleared (`held_at`, `hold_reason`, `hold_reminded_at`); one held at its
 *   first publish (no `published_at`) becomes `active` with `published_at` and `OwnerListingPublished` (`first`), an
 *   `active` one returns to the feed with `released`; the public copies are written again under a new token. The
 *   votes that crossed on its number and the realtor mark of the owner's number are settled
 *   (`VoteService::settleListing()`, DEC-135), or the listing would stay out of the feed as «сдано» and the owner a
 *   realtor. Refused while its owner is blocked. A `rejected` listing returns to `draft` without its reason.
 * - `withdraw()` — any listing with a number that has not left for good: `withdrawn_at`, `withdraw_reason`,
 *   `left_feed_at`, the public copies deleted, `OwnerListingWithdrawn` (`withdrawn`); final for the owner.
 * - `restore()` — a listing withdrawn by mistake returns to what it was (WP-89, R30): the withdrawal and the takedown
 *   mark are cleared; one that was on hold stays on hold, a paused one stays paused, an active one returns to the feed
 *   with its public copies and `released`. Refused once its content is purged, while its owner is blocked, while its
 *   number is on the deny list, and when `delivery:withdraw` took the number down too, before or after (that command
 *   refuses an owner listing today, the rows of earlier releases stay). Bot copies edited at the withdrawal stay edited.
 * - `denyPhone()` — the author key goes on the deny list and every listing with it that has not left is withdrawn; a
 *   draft with it is rejected at its next check.
 * - `allowPhone()` — the author key leaves the deny list. It gives nothing back by itself: the listings that are still
 *   withdrawn and the drafts that are still rejected are returned, each a decision of its own (`restore()`, `release()`).
 */
final class OwnerModeration
{
    public function __construct(private readonly OwnerChecks $checks, private readonly OwnerNoticeRedactor $redactor, private readonly VoteService $votes, private readonly AccessGate $access) {}

    /** @param  array<string, int|float>|null  $counts  the evidence of an automatic hold */
    public function hold(OwnerListing $listing, OwnerHoldReason $reason, string $by, ?array $counts = null): OwnerListing
    {
        return $this->locked($listing, function (OwnerListing $locked) use ($reason, $by, $counts): OwnerListing {
            if ($locked->held_at !== null || $locked->withdrawn_at !== null || $locked->number === null
                || ! in_array($locked->status->value, OwnerListing::COUNTED, true)) {
                return $locked;
            }

            $locked->forceFill(['held_at' => now(), 'hold_reason' => $reason, 'hold_reminded_at' => null])->save();
            WritePublicPhotos::dispatch($locked->id);
            [$id, $number] = [$locked->id, (int) $locked->number];

            if ($counts !== null) {
                OwnerCheckResult::query()->create([
                    'owner_listing_id' => $id,
                    'signal' => $reason->value,
                    'counts' => $counts,
                    'rule_version' => Config::string('owner.checks.rule_version'),
                ]);
                DB::afterCommit(fn () => OwnerListingHeld::dispatch($id, $number, $reason->value));
            }

            DB::afterCommit(fn () => OwnerListingWithdrawn::dispatch($id, $number, 'held'));
            $this->record($id, 'hold', $reason->value, $by);

            return $locked;
        });
    }

    /**
     * Holds every counted listing of the user that is not held yet and closes his phone windows; the block itself is
     * written before (`access:block`). The account's row is locked first, as a publish, a new draft, `release()` and
     * `restore()` lock it: each of them either commits before and is held here, or reads the block after.
     *
     * @return list<int> the numbers held now
     */
    public function holdAccount(User $user, string $by): array
    {
        return PersonalWrites::run(fn (): array => DB::transaction(function () use ($user, $by): array {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $numbers = [];

            $listed = OwnerListing::query()->whereBelongsTo($user)->whereNotNull('number')->whereNull('withdrawn_at')
                ->whereNull('held_at')->whereIn('status', OwnerListing::COUNTED)->orderBy('id')->lockForUpdate()->get();

            foreach ($listed as $listing) {
                $numbers[] = (int) $this->hold($listing, OwnerHoldReason::Moderator, $by)->number;
            }

            OwnerListing::query()->whereBelongsTo($user)->whereNotNull('phone_window_until')->update(['phone_window_until' => null]);

            return $numbers;
        }));
    }

    /**
     * The account is locked before the listing, so a release and `access:block` cannot pass each other.
     *
     * @throws RuntimeException when the listing cannot be released, naming why
     */
    public function release(OwnerListing $listing, string $by, string $reason = 'released'): OwnerListing
    {
        return PersonalWrites::run(fn (): OwnerListing => DB::transaction(function () use ($listing, $by, $reason): OwnerListing {
            $owner = User::query()->whereKey($listing->user_id)->lockForUpdate()->firstOrFail();

            return $this->releaseOf($owner, $listing, $by, $reason);
        }));
    }

    private function releaseOf(User $owner, OwnerListing $listing, string $by, string $reason): OwnerListing
    {
        return $this->locked($listing, function (OwnerListing $locked) use ($owner, $by, $reason): OwnerListing {
            if ($locked->status === OwnerListingStatus::Rejected) {
                $locked->forceFill(['status' => OwnerListingStatus::Draft, 'reject_reason' => null])->save();
                $this->record($locked->id, 'release', $reason, $by);

                return $locked;
            }

            if ($locked->held_at === null || $locked->withdrawn_at !== null || $locked->number === null || in_array($locked->status->value, OwnerListing::GONE, true)) {
                throw new RuntimeException('The listing is neither held nor rejected, or it has left the feed for good.');
            }

            $this->requireUnblocked($owner);
            $first = $locked->published_at === null;
            $locked->forceFill(['held_at' => null, 'hold_reason' => null, 'hold_reminded_at' => null]);

            if ($first) {
                $locked->forceFill(['status' => OwnerListingStatus::Active, 'published_at' => now()]);
            }

            $locked->save();
            [$id, $number] = [$locked->id, (int) $locked->number];
            $this->votes->settleListing($number, $locked->phone_author_key);
            WritePublicPhotos::dispatch($id);

            if ($locked->status === OwnerListingStatus::Active) {
                DB::afterCommit(fn () => OwnerListingPublished::dispatch($id, $number, $first ? 'first' : 'released'));
            }

            $this->record($id, 'release', $reason, $by);

            return $locked;
        });
    }

    public function withdraw(OwnerListing $listing, string $reason, string $by): OwnerListing
    {
        return $this->locked($listing, function (OwnerListing $locked) use ($reason, $by): OwnerListing {
            if ($locked->withdrawn_at !== null || $locked->number === null || in_array($locked->status->value, OwnerListing::GONE, true)) {
                throw new RuntimeException('The listing cannot be withdrawn.');
            }

            [$id, $number] = [$locked->id, (int) $locked->number];
            TakedownMarks::mark([$number]);
            $locked->forceFill(['withdrawn_at' => now(), 'withdraw_reason' => mb_substr(PhoneMasker::mask($reason), 0, 32), 'left_feed_at' => now()])->save();
            WritePublicPhotos::dispatch($id);
            DB::afterCommit(fn () => OwnerListingWithdrawn::dispatch($id, $number, 'withdrawn'));
            $this->record($id, 'withdraw', $reason, $by);
            OwnerRetention::lockRequests($id);
            $this->redactor->forListing($id, RedactionCause::Erased);

            return $locked;
        });
    }

    /**
     * The locks follow the cabinet's order — the number's key, the account, the listing — so a restore and
     * `owner:deny-phone` or `access:block` cannot pass each other; the takedown mark comes last (`TakedownMarks::mark()`
     * locks it too), before the audit is read, so neither can a restore and `delivery:withdraw`. The listing limit is
     * not asked: the owner did not give the place up himself.
     *
     * @throws RuntimeException when the listing cannot be restored, naming why
     */
    public function restore(OwnerListing $listing, string $reason, string $by): OwnerListing
    {
        return PersonalWrites::run(fn (): OwnerListing => DB::transaction(function () use ($listing, $reason, $by): OwnerListing {
            $key = OwnerListing::query()->whereKey($listing->getKey())->value('phone_author_key');
            $this->checks->lockPhone(is_string($key) ? $key : null);
            $owner = User::query()->whereKey($listing->user_id)->lockForUpdate()->firstOrFail();
            $locked = OwnerListing::query()->whereKey($listing->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->purged_at !== null) {
                throw new RuntimeException('The content of the listing is purged already.');
            }

            if ($locked->withdrawn_at === null || $locked->number === null || ! in_array($locked->status->value, OwnerListing::COUNTED, true)) {
                throw new RuntimeException('The listing is not withdrawn.');
            }

            $this->requireUnblocked($owner);

            if ($locked->phone_author_key !== null && OwnerPhoneDenial::query()->whereKey($locked->phone_author_key)->exists()) {
                throw new RuntimeException('The number of the listing is on the deny list.');
            }

            [$id, $number] = [$locked->id, (int) $locked->number];
            ListingMark::query()->whereKey($number)->lockForUpdate()->first();

            // Both takedowns share one mark, so only the audit tells that there was another one.
            if (OperatorAction::query()->where('action', 'delivery.withdraw')->where('subject', (string) $number)->exists()) {
                throw new RuntimeException('The number was also taken down with delivery:withdraw, which this command does not lift.');
            }

            ListingMark::query()->whereKey($number)->update(['taken_down_at' => null]);
            $locked->forceFill(['withdrawn_at' => null, 'withdraw_reason' => null, 'left_feed_at' => null])->save();
            WritePublicPhotos::dispatch($id);

            if ($locked->listed()) {
                DB::afterCommit(fn () => OwnerListingPublished::dispatch($id, $number, 'released'));
            }

            $this->record($id, 'restore', $reason, $by);

            return $locked;
        }));
    }

    /** @return int the listings withdrawn with the key */
    public function denyPhone(string $authorKey, string $reason, string $by, ?string $listingId = null): int
    {
        return PersonalWrites::run(fn (): int => DB::transaction(function () use ($authorKey, $reason, $by, $listingId): int {
            $this->checks->lockPhone($authorKey);
            OwnerPhoneDenial::query()->firstOrCreate(['phone_author_key' => $authorKey], ['reason' => mb_substr(PhoneMasker::mask($reason), 0, 64), 'added_by' => mb_substr($by, 0, 64)]);
            $this->record($listingId, 'deny_phone', $reason, $by);
            $withdrawn = 0;

            foreach (self::countedWith($authorKey)->orderBy('id')->lockForUpdate()->get() as $listing) {
                $this->withdraw($listing, 'deny_phone', $by);
                $withdrawn++;
            }

            return $withdrawn;
        }));
    }

    /** How many listings `denyPhone()` would withdraw now. */
    public function countWithPhone(string $authorKey): int
    {
        return self::countedWith($authorKey)->count();
    }

    /**
     * Under the lock of the number, so it cannot pass a denial, a publish or a restore of the same number. The denial is
     * deleted by a query and not through its model, whose event would name the author key.
     *
     * @return array{withdrawn: Collection<int, OwnerListing>, rejected: Collection<int, OwnerListing>} what still waits
     *                                                                                                  for the operator
     *
     * @throws RuntimeException when the number is not denied
     */
    public function allowPhone(string $authorKey, string $reason, string $by, ?string $listingId = null): array
    {
        return PersonalWrites::run(fn (): array => DB::transaction(function () use ($authorKey, $reason, $by, $listingId): array {
            $this->checks->lockPhone($authorKey);

            if (OwnerPhoneDenial::query()->whereKey($authorKey)->delete() === 0) {
                throw new RuntimeException('The number is not on the deny list.');
            }

            $this->record($listingId, 'allow_phone', $reason, $by);
            $listings = OwnerListing::query()->where('phone_author_key', $authorKey)->whereNull('purged_at');

            return [
                'withdrawn' => (clone $listings)->whereNotNull('number')->whereNotNull('withdrawn_at')
                    ->whereIn('status', OwnerListing::COUNTED)->orderBy('number')->get(['id', 'number', 'withdraw_reason']),
                'rejected' => $listings->where('status', OwnerListingStatus::Rejected)
                    ->where('reject_reason', OwnerRejectReason::Denied)->orderBy('id')->get(['id']),
            ];
        }));
    }

    /** @return Builder<OwnerListing> the listings with the number that a denial withdraws */
    private static function countedWith(string $authorKey): Builder
    {
        return OwnerListing::query()->where('phone_author_key', $authorKey)->whereNotNull('number')
            ->whereNull('withdrawn_at')->whereIn('status', OwnerListing::COUNTED);
    }

    /** @throws RuntimeException while the owner is blocked: nothing of his returns to the feed */
    private function requireUnblocked(User $owner): void
    {
        if ($this->access->isBlocked($owner)) {
            throw new RuntimeException('The owner is blocked: unblock him first (access:unblock).');
        }
    }

    /**
     * @param  callable(OwnerListing): OwnerListing  $step
     */
    private function locked(OwnerListing $listing, callable $step): OwnerListing
    {
        return PersonalWrites::run(fn (): OwnerListing => DB::transaction(
            fn (): OwnerListing => $step(OwnerListing::query()->whereKey($listing->getKey())->lockForUpdate()->firstOrFail())
        ));
    }

    /** The audit row and log line of a moderation step; the publish's automatic hold writes one too (`by: system`). */
    public function record(?string $listingId, string $action, string $reason, string $by): void
    {
        OwnerModerationAction::query()->create([
            'owner_listing_id' => $listingId,
            'action' => $action,
            'reason' => mb_substr(PhoneMasker::mask($reason), 0, 255),
            'by' => mb_substr($by, 0, 64),
            'system_user' => self::systemUser(),
        ]);
        Log::info('Owner moderation', ['listing' => $listingId, 'action' => $action]);
    }

    /** `SUDO_USER`, else the process owner, for a command; `app` inside the application. */
    public static function systemUser(): string
    {
        if (! app()->runningInConsole() || app()->runningUnitTests()) {
            return 'app';
        }

        $sudo = getenv('SUDO_USER');

        if (is_string($sudo) && $sudo !== '') {
            return mb_substr($sudo, 0, 64);
        }

        $owner = function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? null) : null;

        return is_string($owner) && $owner !== '' ? mb_substr($owner, 0, 64) : 'console';
    }
}
