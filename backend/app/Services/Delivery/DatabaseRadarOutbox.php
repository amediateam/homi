<?php

namespace App\Services\Delivery;

use App\Enums\AccessState;
use App\Enums\Delivery\OutboxKind;
use App\Exceptions\Delivery\ClaimBlocked;
use App\Models\Radar;
use App\Models\RadarOutboxItem;
use App\Models\User;
use App\Services\Access\AccessGate;
use App\Services\Delivery\Contracts\RadarOutbox;
use App\Services\Identity\QuietWindow;
use App\Services\Identity\SettingsService;
use App\Services\Listings\ListingPointer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use PDOException;

/**
 * The radar outbox on `radar_outbox` (WP-46; tasks `KV-BE-109`, `KV-BE-110`, `15` §3.5 and §3.6 rows 6–8).
 *
 * - A row is pending while it is neither sent nor failed and no claim younger than `delivery.claim_timeout` (300 s)
 *   holds it (`RadarOutboxItem::scopePending()`); it is due once `release_at` has come.
 * - `dueUsers()` pages the user ids by key, so rows that leave while it pages skip nobody; the caller passes the
 *   database's clock (`DatabaseClock`), the other methods use the worker's.
 * - `claimSend()` claims the items of one send (`claim()` is a send of one item). It first reads, once and outside any
 *   transaction, what may write or call out: the switches of `DeliveryEligibility` (`prepare()`), the user's quiet
 *   window (`SettingsService`: a user without settings gets his default row) and the access gate's decision without
 *   admitting a seat (`AccessGate::peek()`: it writes no grant and keeps out of the API middleware's cached decision).
 *   Only while the gate lets the user through and his quiet hours do not hold the moment, for a user who blocked an
 *   author, it reads the cards of the send's listings HOMI never filed (`DeliveryEligibility::fileAuthor()`), so the
 *   block applies to a listing seconds old; the reads stop at the first card that cannot be read now. Then each row in
 *   its own transaction, locked (`FOR UPDATE` on PostgreSQL), its lock waits bounded by
 *   `delivery.claim_lock_timeout_ms` on PostgreSQL (`lock_timeout`; a wait past it rolls the transaction back and
 *   throws `ClaimBlocked`, the row as it was):
 *   1. it refuses a row that is gone, sent, failed, freshly claimed or not due yet (the planner may have moved it
 *      after the list was read) and changes nothing;
 *   2. it settles a stale claim (below);
 *   3. it reads the row's radar `FOR SHARE`, so a delete or a pause of it and the claim wait for each other;
 *   4. an ineligible row (`DeliveryEligibility::check()`, or a card the source does not know) is failed as
 *      `ineligible`, and a row whose card was refused for a reason of its own for the tenth time (`author_checks`:
 *      a contract error, any other throwable; never contention or an outage) as `author_unchecked`;
 *   5. while any card of the send could not be read — now (`unavailable`, not counted) or for a reason of its own
 *      (`unreadable`, its row's `author_checks` + 1) — every row of the send waits 60 s from the one moment, so a
 *      digest slot stays one digest; a row of a user the gate does not admit — the service paused (DEC-60, team
 *      accounts aside), a closed mode without admission, no seat left (`full`, whose answer `accessWait()` keeps in
 *      one arm), no chat while the gate requires one — waits 15 minutes; both without an attempt; a blocked user is
 *      the eligibility's `access_blocked`, read fresh;
 *   6. while the user's quiet hours hold the moment, the row is held until the window's end — an `instant` row as
 *      `quiet_hold`, neither failed nor claimed, its attempts kept — so a back-off, a deferral or a late run never
 *      sends inside quiet hours;
 *   7. it claims the listing in the ledger with the origin of the row's kind (`instant` → `instant`, `quiet_hold` and
 *      `digest` → `digest`) — a listing the user received already is failed as `duplicate` and the ledger row that
 *      holds it is left alone; else it sets `claimed_at` and answers true.
 *
 *   Two workers claiming one row: the second waits for the lock and finds it claimed. The moment of the claim is the
 *   caller's, else now, to the second (as both databases store `claimed_at`): the claim's token, which every mark
 *   below compares. The delivery job claims a send's items through `claimSend()` at one moment, so the items of a
 *   digest that a claim moves (a deferral, a quiet hold) keep one release time, their group key, though their claims
 *   straddle a second; when one of them throws `ClaimBlocked`, the claims the send took already are given back
 *   (unclaimed, their release time, attempts and kind as they were, their ledger claims released), so the next run
 *   claims the slot whole; rows the send moved before it stay moved.
 * - At most once (DEC-114): the delivery job calls `markSending()` for the items of a send right before it hands them
 *   to the sender, so `sending_at` tells a run that died before its send from one that died during or after it. A
 *   stale claim without `sending_at` sent nothing: its ledger row is its own (the outbox and the ledger are unique on
 *   the same user and listing, and the claim inserted it), so it is released first — before the eligibility check, so
 *   an item that is ineligible now does not leave its ledger row behind — and the row is claimed again like any other.
 *   A stale claim with `sending_at` may have left: it is failed as `unknown_outcome`, its ledger row stays (the listing
 *   counts as delivered) and it is never sent again. `markUnknownOutcome()` does the same for a send that ended in an
 *   exception the sender gives no meaning to. `markSending()` stamps only the rows still claimed at the send's moment
 *   and not stamped yet, locked in id order, and answers their ids: should a run's claim still go stale while the run
 *   lives, and another run claim the row again, the first run finds nothing of it to send.
 * - `markSent()` sets `sent_at` and stores the chat and message on the ledger row. `markFailed()`: permanent sets
 *   `failed_at`; transient clears the claim, counts an attempt and moves `release_at` from now by
 *   `delivery.retry_minutes` (1, 5, then 15 minutes), and the attempt `delivery.max_attempts` (the fifth) is permanent.
 *   `defer()` clears the claim and moves `release_at` by the seconds, without an attempt. Both count from the moment
 *   the caller passes, else now: the delivery job passes one moment for all items of a send, so a digest keeps one
 *   release time (its group key) though its marks straddle a second. All three release the ledger
 *   claim (`DeliveryLedger::release()`, only while no message exists), so the next claim of the row is no duplicate,
 *   and keep the reason in `fail_reason` (32 characters). They and `markSent()` act only on a row still claimed at the
 *   run's moment (`claimed_at` equal to it, neither sent nor failed), so a call for an unclaimed row never releases
 *   another sender's claim — a starter of WP-54 — of the same listing, and a run never marks a row another run claimed
 *   again. Every write that sets or clears a claim clears `sending_at` too, except the unknown outcome, which keeps it
 *   as the moment the send began.
 * - `drop()` deletes the unsent rows a lifecycle listener or `radar:prune` gives up, locked in id order; a stale claim
 *   among them without `sending_at` releases its ledger row first, one with it keeps the row (at most once).
 */
final readonly class DatabaseRadarOutbox implements RadarOutbox
{
    /** The width of `radar_outbox.fail_reason`. */
    private const int MAX_REASON = 32;

    /** How long a send waits while the author of one of its items could not be checked: a card could not be read. */
    private const int AUTHOR_DEFER_SECONDS = 60;

    /** The card refusals of an item's own (not contention, not an outage) after which it fails as `author_unchecked`. */
    private const int MAX_AUTHOR_CHECKS = 10;

    /** How long an item of a user the access gate does not admit (paused, closed mode, no seat) waits. */
    private const int ACCESS_DEFER_SECONDS = 900;

    /** PostgreSQL's SQLSTATE of a lock wait past `lock_timeout`. */
    private const string LOCK_TIMEOUT = '55P03';

    public function __construct(
        private DeliveryLedger $ledger,
        private DeliveryEligibility $eligibility,
        private SettingsService $settings,
        private AccessGate $gate,
        private int $page = 500,
    ) {}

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

    public function claim(OutboxItem $item, ?CarbonImmutable $now = null): bool
    {
        return $this->claimSend([$item], $now ?? CarbonImmutable::now()) !== [];
    }

    public function claimSend(array $items, CarbonImmutable $now): array
    {
        $now = self::token($now);
        $user = $items === [] ? null : User::query()->find($items[0]->userId);

        if ($user === null) {
            return [];
        }

        $this->eligibility->prepare();
        $quiet = $this->settings->get($user)->quietHours;
        $wait = self::accessWait($this->gate->peek($user)->state);
        $authors = $wait === null && ! $quiet->contains($now) ? $this->authors($user, $items) : ['items' => [], 'wait' => false];
        $claimed = [];

        foreach ($items as $item) {
            try {
                if ($this->claimRow($item, $user, $quiet, $wait, $authors['items'][$item->id] ?? null, $authors['wait'], $now)) {
                    $claimed[] = $item;
                }
            } catch (PDOException $failure) {
                if (SqlState::of($failure) !== self::LOCK_TIMEOUT) {
                    throw $failure;
                }

                foreach ($claimed as $taken) {
                    $this->giveBack($taken, $now);
                }

                throw new ClaimBlocked($item->id, $failure);
            }
        }

        return $claimed;
    }

    /**
     * The author checks of a send, for a user who blocked an author (see the class): the answer of
     * `DeliveryEligibility::fileAuthor()` by item id, where it is not null, and whether the send waits. The reads stop
     * at the first card that cannot be read now (the send waits anyway). An `unreadable` card whose refusal is the
     * item's tenth (`MAX_AUTHOR_CHECKS`) turns `author_unchecked`, and the rest of the send goes on without it.
     *
     * @param  list<OutboxItem>  $items
     * @return array{items: array<int, string>, wait: bool}
     */
    private function authors(User $user, array $items): array
    {
        $answers = [];

        foreach ($items as $item) {
            $answer = $this->eligibility->fileAuthor($user, $item->listing->number);

            if ($answer !== null) {
                $answers[$item->id] = $answer;
            }

            if ($answer === 'unavailable') {
                break;
            }
        }

        $counted = array_keys(array_filter($answers, fn (string $answer): bool => $answer === 'unreadable'));
        $checks = $counted === [] ? [] : RadarOutboxItem::query()->whereKey($counted)->pluck('author_checks', 'id')->all();

        foreach ($counted as $id) {
            if ((int) ($checks[$id] ?? 0) + 1 >= self::MAX_AUTHOR_CHECKS) {
                $answers[$id] = 'author_unchecked';
            }
        }

        return ['items' => $answers, 'wait' => in_array('unavailable', $answers, true) || in_array('unreadable', $answers, true)];
    }

    /** The claim's transaction (steps 1–7 of the class), its lock waits bounded on PostgreSQL. */
    private function claimRow(OutboxItem $item, User $user, QuietWindow $quiet, ?int $wait, ?string $author, bool $authorsWait, CarbonImmutable $now): bool
    {
        return DB::transaction(function () use ($item, $user, $quiet, $wait, $author, $authorsWait, $now): bool {
            self::boundLockWaits();
            $row = RadarOutboxItem::query()->whereKey($item->id)->lockForUpdate()->first();

            if ($row === null || $row->user_id !== $user->id || $row->sent_at !== null || $row->failed_at !== null || $row->isFreshlyClaimed($now) || $row->release_at->greaterThan($now)) {
                return false;
            }

            if ($row->claimed_at !== null) {
                if ($row->sending_at !== null) {
                    $this->failUnknown($row, $now);

                    return false;
                }

                $this->ledger->release($user, $row->listing_number);
            }

            $radar = $row->radar_id === null ? null : Radar::query()->whereKey($row->radar_id)->sharedLock()->first();
            $listing = new ListingPointer($row->listing_number, $row->source_channel, $row->source_post_id);

            if ($author === 'listing_gone' || $this->eligibility->check($user, $radar, $listing) !== null) {
                $this->fail($row, 'ineligible', $now);

                return false;
            }

            if ($author === 'author_unchecked') {
                $row->forceFill(['author_checks' => $row->author_checks + 1])->save();
                $this->fail($row, 'author_unchecked', $now);

                return false;
            }

            if ($authorsWait) {
                $this->postpone($row, self::AUTHOR_DEFER_SECONDS, $now, $author === 'unreadable');

                return false;
            }

            if ($wait !== null) {
                $this->postpone($row, $wait, $now);

                return false;
            }

            if ($quiet->contains($now)) {
                $this->hold($row, $quiet, $now);

                return false;
            }

            if (! $this->ledger->claim($user, $listing, $radar, $row->kind->origin())) {
                $this->fail($row, 'duplicate', $now);

                return false;
            }

            $row->forceFill(['claimed_at' => $now, 'sending_at' => null])->save();

            return true;
        });
    }

    public function markSending(array $items, CarbonImmutable $claimedAt): array
    {
        if ($items === []) {
            return [];
        }

        $ids = array_map(fn (OutboxItem $item): int => $item->id, $items);

        return DB::transaction(function () use ($ids, $claimedAt): array {
            $mine = array_values(RadarOutboxItem::query()->whereKey($ids)->where('claimed_at', self::token($claimedAt))
                ->whereNull('sending_at')->whereNull('sent_at')->whereNull('failed_at')
                ->orderBy('id')->lockForUpdate()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());

            if ($mine !== []) {
                RadarOutboxItem::query()->whereKey($mine)->update(['sending_at' => CarbonImmutable::now()->utc()]);
            }

            return $mine;
        });
    }

    public function markUnknownOutcome(OutboxItem $item, CarbonImmutable $claimedAt, ?CarbonImmutable $now = null): void
    {
        $this->whileClaimed($item, $claimedAt, $now, function (RadarOutboxItem $row, User $user, CarbonImmutable $now): void {
            $this->failUnknown($row, $now);
        });
    }

    public function markSent(OutboxItem $item, int $chatId, int $messageId, CarbonImmutable $claimedAt): void
    {
        $this->whileClaimed($item, $claimedAt, null, function (RadarOutboxItem $row, User $user, CarbonImmutable $now) use ($chatId, $messageId): void {
            $row->forceFill(['sent_at' => $now])->save();
            $this->ledger->attachMessage($user, $row->listing_number, $chatId, $messageId);
        });
    }

    public function markFailed(OutboxItem $item, string $reason, bool $permanent, CarbonImmutable $claimedAt, ?CarbonImmutable $now = null): void
    {
        $this->whileClaimed($item, $claimedAt, $now, function (RadarOutboxItem $row, User $user, CarbonImmutable $now) use ($reason, $permanent): void {
            $attempts = $row->attempts + 1;
            $reason = mb_substr($reason, 0, self::MAX_REASON);

            if ($permanent || $attempts >= Config::integer('delivery.max_attempts')) {
                $row->forceFill(['failed_at' => $now, 'fail_reason' => $reason, 'claimed_at' => null, 'sending_at' => null, 'attempts' => $attempts])->save();
            } else {
                $row->forceFill([
                    'claimed_at' => null,
                    'sending_at' => null,
                    'attempts' => $attempts,
                    'fail_reason' => $reason,
                    'release_at' => $now->addMinutes(self::retryMinutes($attempts)),
                ])->save();
            }

            $this->ledger->release($user, $row->listing_number);
        });
    }

    public function defer(OutboxItem $item, int $seconds, CarbonImmutable $claimedAt, ?CarbonImmutable $now = null): void
    {
        $this->whileClaimed($item, $claimedAt, $now, function (RadarOutboxItem $row, User $user, CarbonImmutable $now) use ($seconds): void {
            $row->forceFill(['claimed_at' => null, 'sending_at' => null, 'release_at' => $now->addSeconds(max(1, $seconds))])->save();
            $this->ledger->release($user, $row->listing_number);
        });
    }

    /**
     * Runs the change on the item's row, locked, when the run's claim still holds it: claimed at `$claimedAt` (to the
     * second), neither sent nor failed, and its user still there. The change gets the given moment, or now.
     *
     * @param  callable(RadarOutboxItem, User, CarbonImmutable): void  $change
     */
    private function whileClaimed(OutboxItem $item, CarbonImmutable $claimedAt, ?CarbonImmutable $now, callable $change): void
    {
        $now = ($now ?? CarbonImmutable::now())->utc();

        DB::transaction(function () use ($item, $claimedAt, $change, $now): void {
            $row = RadarOutboxItem::query()->whereKey($item->id)->where('claimed_at', self::token($claimedAt))->lockForUpdate()->first();

            if ($row === null || $row->sent_at !== null || $row->failed_at !== null) {
                return;
            }

            $user = User::query()->find($row->user_id);

            if ($user !== null) {
                $change($row, $user, $now);
            }
        });
    }

    /**
     * Deletes the rows of the query that are not sent and not held by a fresh claim — the caller scopes it with
     * `RadarOutboxItem::scopeUnsent()` — locked in id order, so two drops of one user take their locks in one order. A
     * stale claim among them that was never handed to the sender (`sending_at` null) releases its ledger row first, so
     * the listing is not counted as delivered; one that was keeps it (an unknown outcome, at most once). An unclaimed
     * row has no ledger row of its own and releases nothing: a row on the listing is another sender's. How many rows
     * went.
     *
     * @param  Builder<RadarOutboxItem>  $rows
     */
    public function drop(Builder $rows): int
    {
        return DB::transaction(function () use ($rows): int {
            $locked = (clone $rows)->orderBy('id')->lockForUpdate()->get(['id', 'user_id', 'listing_number', 'claimed_at', 'sending_at']);

            if ($locked->isEmpty()) {
                return 0;
            }

            $unsent = $locked->filter(fn (RadarOutboxItem $row): bool => $row->claimed_at !== null && $row->sending_at === null);
            $users = User::query()->whereKey($unsent->pluck('user_id')->unique()->values()->all())->get()->keyBy('id');

            foreach ($unsent as $row) {
                $user = $users->get($row->user_id);

                if ($user instanceof User) {
                    $this->ledger->release($user, $row->listing_number);
                }
            }

            return (int) RadarOutboxItem::query()->whereKey($locked->modelKeys())->delete();
        });
    }

    /**
     * How long an item waits for the gate's answer (`AccessGate::peek()`), or null when its claim goes on: `granted`
     * goes on, and so does `blocked`, which the eligibility fails as `access_blocked`; the service paused, a closed mode
     * without admission and no chat while the gate requires one wait 15 minutes. `full` — a user without a seat in
     * `open` mode with `max_seats` — is the one arm whose answer is open (deliver, wait, or fail as `access_full`): it
     * waits 15 minutes like a closed mode until the product decides.
     */
    private static function accessWait(AccessState $access): ?int
    {
        return match ($access) {
            AccessState::Granted, AccessState::Blocked => null,
            AccessState::Full => self::ACCESS_DEFER_SECONDS,
            AccessState::Paused, AccessState::Private, AccessState::Invite, AccessState::Join => self::ACCESS_DEFER_SECONDS,
        };
    }

    /**
     * Gives the run's claim of the item back before anything was handed to the sender: unclaimed, its release time and
     * attempts as they were, its ledger claim released — so the next run claims it with the rest of its slot.
     */
    private function giveBack(OutboxItem $item, CarbonImmutable $claimedAt): void
    {
        $this->whileClaimed($item, $claimedAt, null, function (RadarOutboxItem $row, User $user): void {
            if ($row->sending_at !== null) {
                return;
            }

            $row->forceFill(['claimed_at' => null])->save();
            $this->ledger->release($user, $row->listing_number);
        });
    }

    /**
     * Bounds the lock waits of the open transaction by `delivery.claim_lock_timeout_ms` on PostgreSQL (`lock_timeout`,
     * local to the transaction): a wait past it fails with SQLSTATE `55P03` and rolls the transaction back. Nothing
     * elsewhere (SQLite waits for no row lock).
     */
    private static function boundLockWaits(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::select('select set_config(?, ?, true)', ['lock_timeout', max(1, Config::integer('delivery.claim_lock_timeout_ms')).'ms']);
        }
    }

    /** The moment as the claim's token: UTC, to the second, as both databases store `claimed_at`. */
    private static function token(CarbonImmutable $moment): CarbonImmutable
    {
        return $moment->utc()->startOfSecond();
    }

    /**
     * Releases the row again the seconds after the moment, unclaimed and unfailed, without an attempt; with
     * `$countAuthor` its card refused for a reason of its own once more (`author_checks` + 1).
     */
    private function postpone(RadarOutboxItem $row, int $seconds, CarbonImmutable $now, bool $countAuthor = false): void
    {
        $row->forceFill([
            'claimed_at' => null,
            'sending_at' => null,
            'release_at' => $now->addSeconds($seconds),
            ...($countAuthor ? ['author_checks' => $row->author_checks + 1] : []),
        ])->save();
    }

    /**
     * Holds the row until the end of the quiet window that holds the moment, unclaimed and unfailed, its attempts kept:
     * an `instant` row turns `quiet_hold` and leaves with the morning digest, a held or digest row keeps its kind.
     */
    private function hold(RadarOutboxItem $row, QuietWindow $quiet, CarbonImmutable $now): void
    {
        $row->forceFill([
            'kind' => $row->kind === OutboxKind::Instant ? OutboxKind::QuietHold : $row->kind,
            'release_at' => ($quiet->endAfter($now) ?? $now)->utc(),
            'claimed_at' => null,
            'sending_at' => null,
        ])->save();
    }

    private function fail(RadarOutboxItem $row, string $reason, CarbonImmutable $now): void
    {
        $row->forceFill(['failed_at' => $now, 'fail_reason' => $reason, 'claimed_at' => null, 'sending_at' => null])->save();
    }

    /** Fails the row for good as `unknown_outcome`, its ledger row kept and its `sending_at` too (when the send began). */
    private function failUnknown(RadarOutboxItem $row, CarbonImmutable $now): void
    {
        $row->forceFill(['failed_at' => $now, 'fail_reason' => 'unknown_outcome', 'claimed_at' => null, 'attempts' => $row->attempts + 1])->save();
    }

    /** The back-off of the attempt (1-based): its entry of `delivery.retry_minutes`, the last one for every later attempt. */
    private static function retryMinutes(int $attempt): int
    {
        $minutes = array_values(array_filter(Config::array('delivery.retry_minutes'), is_int(...)));

        return $minutes === [] ? 1 : $minutes[min($attempt, count($minutes)) - 1];
    }
}
