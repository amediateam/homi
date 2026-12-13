<?php

namespace App\Services\Owner;

use App\Enums\OwnerListingStatus;
use App\Enums\RedactionCause;
use App\Events\Owner\OwnerListingErased;
use App\Exceptions\Privacy\ErasureKeyMissing;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\OwnerPhoneDenial;
use App\Services\Delivery\SqlState;
use App\Services\Listings\ListingRefs;
use App\Services\Listings\TakedownMarks;
use App\Services\Notices\OwnerNoticeRedactor;
use App\Services\Privacy\ErasureLedger;
use App\Services\Privacy\SubjectKey;
use App\Services\Telegram\Metrics\BotMetrics;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The owner cabinet's retention (WP-84 part B, "Erasure and retention"), run by `owner:purge` and repeated by
 * `privacy:replay-erasures`:
 *
 * - a listing that left the feed for good (`left_feed_at`) more than `owner.retention_days` ago is purged: its phone
 *   with the consent and the author key, texts, points, paused edits and photos (the originals with their last
 *   reference) go, `purged_at` is set, and its requests are deleted after their owner notices are redacted as `pruned`
 *   (`OwnerNoticeRedactor`, WP-89 P17); price, city, district, rooms and area stay for statistics. A numbered listing's
 *   row of `listing_refs` is retired in the same transaction (`ListingRefs::forgetNative()`, WP-86), a replay
 *   included, and the listing raises `OwnerListingErased` (`purged`) after the commit;
 * - a draft or a `rejected` listing unchanged for `owner.drafts.max_age_days` is deleted with its photo references
 *   (the same deletion as the owner's `DELETE`);
 * - a deny-list entry goes `owner.denials.max_age_days` after its last hit (else its creation).
 *
 * Every purge and deletion of a listing writes an `owner_listing` object to the erasure ledger after the commit (the
 * HMAC of the ULID, `SubjectKey::hashValue()`; no id, no number), so a restore of an older dump repeats it. A replay
 * writes no object and raises no event; it purges a listing the restored database still shows in the feed too (status
 * `removed`, left the feed now).
 */
final class OwnerRetention
{
    public function __construct(
        private readonly OwnerPhotoService $photos,
        private readonly ErasureLedger $ledger,
        private readonly ListingRefs $refs,
        private readonly OwnerNoticeRedactor $redactor,
    ) {}

    /** The ledger hash of a listing; outside `local` and `testing` without `ERASURE_SUBJECT_KEY` → `503`. */
    public static function hashOf(string $listingId): string
    {
        try {
            return SubjectKey::hashValue($listingId);
        } catch (ErasureKeyMissing) {
            throw new SourceUnavailable;
        }
    }

    /** @return array{purged: int, drafts: int, denials: int, failed: int} */
    public function run(): array
    {
        $counts = ['purged' => 0, 'drafts' => 0, 'denials' => 0, 'failed' => 0];
        $left = CarbonImmutable::now()->subDays(Config::integer('owner.retention_days'));
        $unchanged = CarbonImmutable::now()->subDays(Config::integer('owner.drafts.max_age_days'));

        $passes = [
            'purged' => [OwnerListing::query()->whereNull('purged_at')->where('left_feed_at', '<', $left), $this->purge(...)],
            'drafts' => [OwnerListing::query()->whereIn('status', [OwnerListingStatus::Draft, OwnerListingStatus::Rejected])
                ->where('updated_at', '<', $unchanged), $this->deleteStale(...)],
        ];
        foreach ($passes as $kind => [$query, $write]) {
            $query->select('id')->eachById(function (OwnerListing $listing) use ($kind, $write, &$counts): void {
                try {
                    $counts[$kind] += (int) $write($listing->id);
                } catch (Throwable $failure) {
                    $counts['failed']++;
                    Log::error('owner.retention_listing_failed', [
                        'subject' => substr(SubjectKey::hashValue($listing->id), 0, 12),
                        'class' => $failure::class,
                        'sqlstate' => SqlState::of($failure),
                    ]);
                    app(BotMetrics::class)->increment('owner_retention_failed_total');
                }
            }, 100);
        }

        $counts['denials'] = OwnerPhoneDenial::query()
            ->whereRaw('coalesce(last_hit_at, created_at) < ?', [CarbonImmutable::now()->subDays(Config::integer('owner.denials.max_age_days'))])
            ->delete();

        return $counts;
    }

    /** Purges the listing when it is due (or, in a replay, whenever it is not purged yet); whether it did. */
    public function purge(string $listingId, bool $replay = false): bool
    {
        $hash = SubjectKey::hashValue($listingId);
        $due = CarbonImmutable::now()->subDays(Config::integer('owner.retention_days'));

        return $this->transaction(function () use ($listingId, $replay, $due, $hash): bool {
            $listing = OwnerListing::query()->whereKey($listingId)->lockForUpdate()->first();

            if ($listing === null || $listing->purged_at !== null || (! $replay && ($listing->left_feed_at === null || $listing->left_feed_at->gte($due)))) {
                return false;
            }

            if ($listing->number !== null) {
                TakedownMarks::mark([$listing->number]);
            }

            if ($listing->left_feed_at === null) {
                $listing->forceFill(['status' => OwnerListingStatus::Removed, 'left_feed_at' => now()]);
            }

            $this->photos->forget($listing);
            $this->redactor->forRequests(self::requestIds($listing->id), RedactionCause::Pruned);
            $this->redactor->forListing($listing->id, RedactionCause::Pruned);
            ContactRequest::query()->where('owner_listing_id', $listing->id)->delete();
            $listing->forceFill([
                'phone' => null, 'phone_author_key' => null, 'phone_error' => null, 'phone_window_until' => null,
                'phone_consented_at' => null, 'phone_consent_version' => null, 'description' => null, 'landmark' => null,
                'location' => null, 'shown_location' => null, 'paused_edits' => null, 'photo_token' => null,
                'photo_set' => null, 'purged_at' => now(),
            ])->save();

            if ($listing->number !== null) {
                $this->refs->forgetNative($listing->number);
            }

            if (! $replay) {
                [$id, $number] = [$listing->id, $listing->number];
                DB::afterCommit(function () use ($hash, $id, $number): void {
                    $this->ledger->record(ErasureLedger::KIND_OWNER_LISTING, $hash, ErasureLedger::MODE_PURGE);

                    if ($number !== null) {
                        OwnerListingErased::dispatch($id, $number, 'purged');
                    }
                });
            }

            return true;
        });
    }

    /** Deletes a stale draft or rejected listing (or, in a replay, any listing the ledger says was deleted). */
    public function deleteStale(string $listingId, bool $replay = false): bool
    {
        $hash = SubjectKey::hashValue($listingId);
        $unchanged = CarbonImmutable::now()->subDays(Config::integer('owner.drafts.max_age_days'));

        return $this->transaction(function () use ($listingId, $replay, $unchanged, $hash): bool {
            $listing = OwnerListing::query()->whereKey($listingId)->lockForUpdate()->first();
            $stale = $listing !== null && in_array($listing->status, [OwnerListingStatus::Draft, OwnerListingStatus::Rejected], true)
                && $listing->updated_at->lt($unchanged);

            if ($listing === null || (! $replay && ! $stale)) {
                return false;
            }

            if ($listing->number !== null) {
                TakedownMarks::mark([$listing->number]);
            }

            $this->photos->forget($listing);
            $this->redactor->forRequests(self::requestIds($listing->id), RedactionCause::Pruned);
            $this->redactor->forListing($listing->id, RedactionCause::Pruned);
            $listing->delete();

            if (! $replay) {
                DB::afterCommit(fn () => $this->ledger->record(ErasureLedger::KIND_OWNER_LISTING, $hash, ErasureLedger::MODE_DELETE));
            }

            return true;
        });
    }

    /** @param Closure(): bool $write */
    private function transaction(Closure $write): bool
    {
        return PersonalWrites::run(function () use ($write): bool {
            $attempts = DB::transactionLevel() === 0 ? 3 : 1;

            for ($attempt = 1; ; $attempt++) {
                try {
                    return DB::transaction($write);
                } catch (Throwable $failure) {
                    $state = SqlState::of($failure);
                    if ($attempt >= $attempts || ! in_array($state, ['40P01', '40001'], true)) {
                        throw $failure;
                    }

                    app(BotMetrics::class)->increment('owner_retention_retries_total');
                    Log::warning('owner.retention_transaction_retry', ['sqlstate' => $state]);
                    usleep(random_int(20_000, 80_000) * $attempt);
                }
            }
        });
    }

    /** Locks the listing's requests to keep contact_requests before bot_notices. */
    public static function lockRequests(string $listingId): void
    {
        self::requestIds($listingId);
    }

    /**
     * The ids of the listing's requests, locked: their owner notices are redacted before the requests go (P17).
     *
     * @return list<string>
     */
    public static function requestIds(string $listingId): array
    {
        /** @var list<string> */
        return ContactRequest::query()->where('owner_listing_id', $listingId)->orderBy('id')->lockForUpdate()->pluck('id')->all();
    }
}
