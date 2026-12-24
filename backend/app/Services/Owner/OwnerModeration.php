<?php

namespace App\Services\Owner;

use App\Enums\OwnerHoldReason;
use App\Enums\OwnerListingStatus;
use App\Enums\RedactionCause;
use App\Events\Owner\OwnerListingHeld;
use App\Events\Owner\OwnerListingPublished;
use App\Events\Owner\OwnerListingWithdrawn;
use App\Jobs\Owner\WritePublicPhotos;
use App\Models\OwnerCheckResult;
use App\Models\OwnerListing;
use App\Models\OwnerModerationAction;
use App\Models\OwnerPhoneDenial;
use App\Services\Listings\PhoneMasker;
use App\Services\Listings\TakedownMarks;
use App\Services\Notices\OwnerNoticeRedactor;
use App\Services\Personal\VoteService;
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
 * - `release()` — a held listing: the hold is cleared (`held_at`, `hold_reason`, `hold_reminded_at`); one held at its
 *   first publish (no `published_at`) becomes `active` with `published_at` and `OwnerListingPublished` (`first`), an
 *   `active` one returns to the feed with `released`; the public copies are written again under a new token. The
 *   votes that crossed on its number and the realtor mark of the owner's number are settled
 *   (`VoteService::settleListing()`, DEC-135), or the listing would stay out of the feed as «сдано» and the owner a
 *   realtor. A `rejected` listing returns to `draft` without its reason.
 * - `withdraw()` — any listing with a number that has not left for good: `withdrawn_at`, `withdraw_reason`,
 *   `left_feed_at`, the public copies deleted, `OwnerListingWithdrawn` (`withdrawn`); final.
 * - `denyPhone()` — the author key goes on the deny list and every listing with it that has not left is withdrawn; a
 *   draft with it is rejected at its next check.
 */
final class OwnerModeration
{
    public function __construct(private readonly OwnerChecks $checks, private readonly OwnerNoticeRedactor $redactor, private readonly VoteService $votes) {}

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

    public function release(OwnerListing $listing, string $by, string $reason = 'released'): OwnerListing
    {
        return $this->locked($listing, function (OwnerListing $locked) use ($by, $reason): OwnerListing {
            if ($locked->status === OwnerListingStatus::Rejected) {
                $locked->forceFill(['status' => OwnerListingStatus::Draft, 'reject_reason' => null])->save();
                $this->record($locked->id, 'release', $reason, $by);

                return $locked;
            }

            if ($locked->held_at === null || $locked->withdrawn_at !== null || $locked->number === null || in_array($locked->status->value, OwnerListing::GONE, true)) {
                throw new RuntimeException('The listing is neither held nor rejected, or it has left the feed for good.');
            }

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

    /** @return int the listings withdrawn with the key */
    public function denyPhone(string $authorKey, string $reason, string $by, ?string $listingId = null): int
    {
        return PersonalWrites::run(fn (): int => DB::transaction(function () use ($authorKey, $reason, $by, $listingId): int {
            $this->checks->lockPhone($authorKey);
            OwnerPhoneDenial::query()->firstOrCreate(['phone_author_key' => $authorKey], ['reason' => mb_substr(PhoneMasker::mask($reason), 0, 64), 'added_by' => mb_substr($by, 0, 64)]);
            $this->record($listingId, 'deny_phone', $reason, $by);
            $withdrawn = 0;

            $listed = OwnerListing::query()->where('phone_author_key', $authorKey)->whereNotNull('number')
                ->whereNull('withdrawn_at')->whereIn('status', OwnerListing::COUNTED)->orderBy('id')->lockForUpdate()->get();

            foreach ($listed as $listing) {
                $this->withdraw($listing, 'deny_phone', $by);
                $withdrawn++;
            }

            return $withdrawn;
        }));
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
