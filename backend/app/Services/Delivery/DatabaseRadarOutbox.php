<?php

namespace App\Services\Delivery;

use App\Models\Radar;
use App\Models\RadarOutboxItem;
use App\Models\User;
use App\Services\Delivery\Contracts\RadarOutbox;
use App\Services\Listings\ListingPointer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * The radar outbox on `radar_outbox` (WP-46; tasks `KV-BE-109`, `KV-BE-110`, `15` §3.5 and §3.6 rows 6–8).
 *
 * - A row is pending while it is neither sent nor failed and no claim younger than `delivery.claim_timeout` (300 s)
 *   holds it (`RadarOutboxItem::scopePending()`); it is due once `release_at` has come.
 * - `dueUsers()` pages the user ids by key, so rows that leave while it pages skip nobody; the caller passes the
 *   database's clock (`DatabaseClock`), the other methods use the worker's.
 * - `claim()`, in one transaction with the row locked (`FOR UPDATE` on PostgreSQL): refuses a row that is gone, sent,
 *   failed, freshly claimed or not due yet (the planner may have moved it after the list was read) and changes
 *   nothing; asks `DeliveryEligibility` (whose switches `prepare()` read before the transaction) — an ineligible row
 *   is failed as `ineligible`; claims the listing in the ledger with the origin of the row's kind (`instant` →
 *   `instant`, `quiet_hold` and `digest` → `digest`) — a listing the user received already is failed as `duplicate`
 *   and the ledger row that holds it is left alone; else sets `claimed_at` and answers true. Two workers claiming one
 *   row: the second waits for the lock and finds it claimed.
 * - A stale claim is re-claimed: the run that held it died between its claim and its mark. Its ledger row is its own
 *   (the outbox and the ledger are unique on the same user and listing, and a claimed row's claim inserted it), so the
 *   re-claim releases it first and claims again; otherwise it would fail as `duplicate`. When that run died after the
 *   message went out, the listing arrives twice — preferred over never.
 * - `markSent()` sets `sent_at` and stores the chat and message on the ledger row. `markFailed()`: permanent sets
 *   `failed_at`; transient clears the claim, counts an attempt and moves `release_at` from now by
 *   `delivery.retry_minutes` (1, 5, then 15 minutes), and the attempt `delivery.max_attempts` (the fifth) is permanent.
 *   `defer()` clears the claim and moves `release_at` by the seconds, without an attempt. Both count from the moment
 *   the caller passes, else now: the delivery job passes one moment for all items of a send, so a digest keeps one
 *   release time (its group key) though its marks straddle a second. All three release the ledger
 *   claim (`DeliveryLedger::release()`, only while no message exists), so the next claim of the row is no duplicate,
 *   and keep the reason in `fail_reason` (32 characters). They act only on a row this outbox claimed (`claimed_at`
 *   set, neither sent nor failed), so a call for an unclaimed row never releases another sender's claim — a starter of
 *   WP-54 — of the same listing.
 */
final readonly class DatabaseRadarOutbox implements RadarOutbox
{
    /** The width of `radar_outbox.fail_reason`. */
    private const int MAX_REASON = 32;

    public function __construct(private DeliveryLedger $ledger, private DeliveryEligibility $eligibility, private int $page = 500) {}

    public function dueUsers(CarbonImmutable $now): LazyCollection
    {
        $now = $now->utc();

        return LazyCollection::make(function () use ($now): iterable {
            $after = 0;

            do {
                $ids = RadarOutboxItem::query()->pending($now)->where('release_at', '<=', $now)->where('user_id', '>', $after)
                    ->distinct()->orderBy('user_id')->limit($this->page)->pluck('user_id')
                    ->map(fn (mixed $id): int => (int) $id)->all();

                foreach ($ids as $id) {
                    yield $id;
                }

                $after = $ids === [] ? $after : $ids[array_key_last($ids)];
            } while (count($ids) === $this->page);
        });
    }

    public function dueFor(User $user, CarbonImmutable $now): Collection
    {
        $now = $now->utc();

        return RadarOutboxItem::query()->where('user_id', $user->id)->pending($now)->where('release_at', '<=', $now)
            ->orderBy('matched_at')->orderBy('id')->get()
            ->toBase()->map(fn (RadarOutboxItem $row): OutboxItem => OutboxItem::fromModel($row))->values();
    }

    public function claim(OutboxItem $item): bool
    {
        $now = CarbonImmutable::now()->utc();
        $this->eligibility->prepare();

        return DB::transaction(function () use ($item, $now): bool {
            $row = RadarOutboxItem::query()->whereKey($item->id)->lockForUpdate()->first();

            if ($row === null || $row->sent_at !== null || $row->failed_at !== null || $row->isFreshlyClaimed($now) || $row->release_at->greaterThan($now)) {
                return false;
            }

            $user = User::query()->find($row->user_id);

            if ($user === null) {
                return false;
            }

            $radar = $row->radar_id === null ? null : Radar::query()->find($row->radar_id);
            $listing = new ListingPointer($row->listing_number, $row->source_channel, $row->source_post_id);

            if ($this->eligibility->check($user, $radar, $listing) !== null) {
                $this->fail($row, 'ineligible', $now);

                return false;
            }

            if ($row->claimed_at !== null) {
                $this->ledger->release($user, $row->listing_number);
            }

            if (! $this->ledger->claim($user, $listing, $radar, $row->kind->origin())) {
                $this->fail($row, 'duplicate', $now);

                return false;
            }

            $row->forceFill(['claimed_at' => $now])->save();

            return true;
        });
    }

    public function markSent(OutboxItem $item, int $chatId, int $messageId): void
    {
        $this->whileClaimed($item, null, function (RadarOutboxItem $row, User $user, CarbonImmutable $now) use ($chatId, $messageId): void {
            $row->forceFill(['sent_at' => $now])->save();
            $this->ledger->attachMessage($user, $row->listing_number, $chatId, $messageId);
        });
    }

    public function markFailed(OutboxItem $item, string $reason, bool $permanent, ?CarbonImmutable $now = null): void
    {
        $this->whileClaimed($item, $now, function (RadarOutboxItem $row, User $user, CarbonImmutable $now) use ($reason, $permanent): void {
            $attempts = $row->attempts + 1;
            $reason = mb_substr($reason, 0, self::MAX_REASON);

            if ($permanent || $attempts >= Config::integer('delivery.max_attempts')) {
                $row->forceFill(['failed_at' => $now, 'fail_reason' => $reason, 'claimed_at' => null, 'attempts' => $attempts])->save();
            } else {
                $row->forceFill([
                    'claimed_at' => null,
                    'attempts' => $attempts,
                    'fail_reason' => $reason,
                    'release_at' => $now->addMinutes(self::retryMinutes($attempts)),
                ])->save();
            }

            $this->ledger->release($user, $row->listing_number);
        });
    }

    public function defer(OutboxItem $item, int $seconds, ?CarbonImmutable $now = null): void
    {
        $this->whileClaimed($item, $now, function (RadarOutboxItem $row, User $user, CarbonImmutable $now) use ($seconds): void {
            $row->forceFill(['claimed_at' => null, 'release_at' => $now->addSeconds(max(1, $seconds))])->save();
            $this->ledger->release($user, $row->listing_number);
        });
    }

    /**
     * Runs the change on the item's row, locked, when this outbox holds a claim on it: claimed, neither sent nor
     * failed, and its user still there. The change gets the given moment, or now.
     *
     * @param  callable(RadarOutboxItem, User, CarbonImmutable): void  $change
     */
    private function whileClaimed(OutboxItem $item, ?CarbonImmutable $now, callable $change): void
    {
        $now = ($now ?? CarbonImmutable::now())->utc();

        DB::transaction(function () use ($item, $change, $now): void {
            $row = RadarOutboxItem::query()->whereKey($item->id)->lockForUpdate()->first();

            if ($row === null || $row->claimed_at === null || $row->sent_at !== null || $row->failed_at !== null) {
                return;
            }

            $user = User::query()->find($row->user_id);

            if ($user !== null) {
                $change($row, $user, $now);
            }
        });
    }

    private function fail(RadarOutboxItem $row, string $reason, CarbonImmutable $now): void
    {
        $row->forceFill(['failed_at' => $now, 'fail_reason' => $reason, 'claimed_at' => null])->save();
    }

    /** The back-off of the attempt (1-based): its entry of `delivery.retry_minutes`, the last one for every later attempt. */
    private static function retryMinutes(int $attempt): int
    {
        $minutes = array_values(array_filter(Config::array('delivery.retry_minutes'), is_int(...)));

        return $minutes === [] ? 1 : $minutes[min($attempt, count($minutes)) - 1];
    }
}
