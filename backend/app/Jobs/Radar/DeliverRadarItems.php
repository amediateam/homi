<?php

namespace App\Jobs\Radar;

use App\Exceptions\Delivery\ClaimBlocked;
use App\Exceptions\Delivery\SendDeferred;
use App\Exceptions\Delivery\SendFailed;
use App\Models\User;
use App\Services\Delivery\Contracts\RadarOutbox;
use App\Services\Delivery\Contracts\RadarSender;
use App\Services\Delivery\NullRadarSender;
use App\Services\Delivery\OutboxItem;
use App\Services\Delivery\SqlState;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Services\Telegram\Metrics\MetricLabels;
use App\Telegram\Analytics\BotEvents;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Sends one user's due radar items through the bound `RadarSender` (WP-46; the sender is WP-57's). It reads
 * `RadarOutbox::dueFor()` and goes through the sends in the order of their first match: each `instant` item is one
 * card (`sendCard()`); the `quiet_hold` and `digest` items that share a release time are one digest
 * (`sendDigest()`) — one digest per user and slot. The items of a send are claimed together right before it
 * (`RadarOutbox::claimSend()`, at one moment read once, to the second: the claims' token; an item the claim refuses,
 * ineligible or a duplicate, is left out; a send with no item left is skipped) and marked after it, each mark with
 * that moment:
 *
 * - success: `markSent()` with the message, for every item of the send;
 * - `SendFailed`: `markFailed()` with its reason and permanence for every item of the send; the loop goes on;
 * - `SendDeferred` (caught before `SendFailed`, its parent): `defer()` every item of the send by `retryIn` seconds
 *   without an attempt, stop the loop for this user and dispatch the job again with that delay, so pacing never uses
 *   up attempts;
 * - both mark the items of one send from one moment, read once, so a digest that failed or was deferred keeps one
 *   release time and leaves again as one digest, even when its marks straddle a second; the claims of one send share
 *   one moment too, so items a claim defers or holds stay one group;
 * - any other exception of the sender does not say whether the message left (the contract of `RadarSender`): every
 *   item of the send is failed as `unknown_outcome` with its ledger row kept, so it never leaves twice (at most once,
 *   DEC-114), and the exception fails the job (one try) for the failed-jobs record.
 *
 * A run is bounded: at most `delivery.sends_per_run` (20) sends, each one card or one digest of at most
 * `delivery.digest_max_items` (50) items, the oldest matches first, and no send is started once the run is 30 s old
 * (of its 50). When more is due than one run takes — further sends, or the rest of a large slot, which stays due as it
 * is — the job dispatches itself again with a delay of a second. The bounds keep a user's backlog short of the timeout
 * as a rule, not always: a send started just before 30 s whose claims each read a card can still reach it. A run
 * killed there leaves stale claims, which the next claims settle — the stamped ones as unknown outcomes, the others
 * claimed again — so nothing leaves twice (DEC-114).
 *
 * Right before the sender is called, `markSending()` stamps the items of the send still claimed at its moment, in one
 * statement, and the send carries only those (none left: skipped). A run that dies before that leaves stale claims
 * without the stamp, which a later run claims again; one that dies during or after the send (killed, or `markSent()`
 * failing) leaves them stamped, and the next claim fails them as `unknown_outcome`. A claim that waits past
 * `delivery.claim_lock_timeout_ms` for a lock (`ClaimBlocked`; the send's claims are given back) ends the run with a
 * warning of ids only and dispatches the job again 5 s later — no failed job.
 *
 * While `radar.matching_enabled` is off (the one switch that stops the radars, their delivery included) or
 * `NullRadarSender` is bound (until WP-57) it returns before reading anything, so nothing is claimed and the items wait
 * untouched. It carries the internal user id, not the model, and stops when the user is gone (an erased user leaves no
 * job that recreates rows, `15` §3.6 row 9). Queue `notifications`: outbound sends must not wait behind incoming
 * updates on `telegram`. Unique per user only until it is processed (`ShouldBeUniqueUntilProcessing`): with plain
 * `ShouldBeUnique` the lock would be held until `handle()` returns (`CallQueuedHandler`), so the job's own re-dispatch
 * after a deferral would be dropped silently. Two runs for one user — one re-dispatched, one of `radar:release` — never
 * overlap all the same: each run takes the cache lock `radar:deliver:<user id>` (60 s, longer than its timeout;
 * released when it ends) after the switch and sender checks, and a run that finds it taken sends nothing and dispatches
 * the job again 5 s later, so one slot leaves as one digest; the claim per item still keeps any overlap at most once.
 * The timeout (50 s) stays below the 60 s of the `notifications` supervisor and the 90 s `retry_after` of the
 * connection, and far below `delivery.claim_timeout`; a claim's lock waits are bounded by
 * `delivery.claim_lock_timeout_ms` (10 s), and should a claim still go stale while its run lives, the claims' token
 * keeps that run from sending or marking a row another run claimed again.
 */
class DeliverRadarItems implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 50;

    /** How long the lock of a waiting job may outlive a job that was never processed. */
    public int $uniqueFor = 600;

    /** How long after a claim that waited past its lock timeout the run is dispatched again (s). */
    private const int BLOCKED_RETRY_SECONDS = 5;

    /** After how many seconds of its 50 a run starts no further send, and dispatches itself again for the rest. */
    private const int TIME_BUDGET_SECONDS = 30;

    /** How long the user's delivery lock may outlive a run that died (s): longer than the job's timeout. */
    private const int LOCK_SECONDS = 60;

    /** How long after it found the user's delivery lock taken the run is dispatched again (s). */
    private const int BUSY_RETRY_SECONDS = 5;

    public function __construct(public readonly int $userId)
    {
        $this->onQueue('notifications');
    }

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(RadarOutbox $outbox, RadarSender $sender): void
    {
        if (! Config::boolean('radar.matching_enabled') || $sender instanceof NullRadarSender) {
            return;
        }

        $lock = Cache::lock('radar:deliver:'.$this->userId, self::LOCK_SECONDS);

        if (! $lock->get()) {
            self::dispatch($this->userId)->delay(self::BUSY_RETRY_SECONDS);

            return;
        }

        try {
            $this->deliver($outbox, $sender);
        } catch (QueryException $failure) {
            $state = SqlState::of($failure) ?? 'unknown';

            throw new RuntimeException("The radar delivery database operation failed (SQLSTATE {$state}).");
        } finally {
            $lock->release();
        }
    }

    /** The run under the user's lock (see the class). */
    private function deliver(RadarOutbox $outbox, RadarSender $sender): void
    {
        $user = User::query()->find($this->userId);

        if ($user === null) {
            return;
        }

        app(BotEvents::class)->scope($user, fn () => $this->deliverFor($user, $outbox, $sender));
    }

    private function deliverFor(User $user, RadarOutbox $outbox, RadarSender $sender): void
    {
        $started = CarbonImmutable::now();
        ['sends' => $sends, 'more' => $more] = self::sends($outbox->dueFor($user, $started), max(1, Config::integer('delivery.digest_max_items')));
        $budget = max(1, Config::integer('delivery.sends_per_run'));
        $metrics = app(BotMetrics::class);

        if (count($sends) > $budget) {
            $sends = array_slice($sends, 0, $budget);
            $more = true;
        }

        foreach ($sends as $items) {
            if ($started->diffInSeconds(CarbonImmutable::now()) >= self::TIME_BUDGET_SECONDS) {
                $more = true;

                break;
            }

            $moment = CarbonImmutable::now()->utc()->startOfSecond();

            try {
                $claimed = $outbox->claimSend($items, $moment);
            } catch (ClaimBlocked $blocked) {
                Log::warning('A radar claim waited past delivery.claim_lock_timeout_ms; the delivery run ends and runs again.', ['user' => $this->userId, 'item' => $blocked->itemId]);
                self::dispatch($this->userId)->delay(self::BLOCKED_RETRY_SECONDS);

                return;
            }

            $cutoff = $moment->subHours(Config::integer('delivery.max_age_hours'));
            $fresh = [];
            $expired = 0;

            foreach ($claimed as $item) {
                if ($item->matchedAt->lessThan($cutoff)) {
                    $expired += (int) $outbox->markFailed($item, 'expired', true, $moment);
                } else {
                    $fresh[] = $item;
                }
            }

            if ($expired > 0) {
                $metrics->increment('delivery_failed_total', ['reason' => 'expired'], $expired);
            }

            $claimed = $fresh;
            $stamped = $claimed === [] ? [] : $outbox->markSending($claimed, $moment);
            $claimed = array_values(array_filter($claimed, fn (OutboxItem $item): bool => in_array($item->id, $stamped, true)));

            if ($claimed === []) {
                continue;
            }

            try {
                $message = $claimed[0]->kind->isHeld() ? $sender->sendDigest($user, $claimed) : $sender->sendCard($user, $claimed[0]);
            } catch (SendDeferred $deferred) {
                $now = CarbonImmutable::now();

                foreach ($claimed as $item) {
                    $outbox->defer($item, $deferred->retryIn, $moment, $now);
                }

                self::dispatch($this->userId)->delay(max(1, $deferred->retryIn));

                return;
            } catch (SendFailed $failed) {
                $now = CarbonImmutable::now();
                $failures = 0;

                foreach ($claimed as $item) {
                    $failures += (int) $outbox->markFailed($item, $failed->reason, $failed->permanent, $moment, $now);
                }

                if ($failures > 0) {
                    $metrics->increment('delivery_failed_total', ['reason' => MetricLabels::deliveryFailureReason($failed->reason)], $failures);
                }

                continue;
            } catch (Throwable $unknown) {
                $now = CarbonImmutable::now();
                $failures = 0;

                foreach ($claimed as $item) {
                    $failures += (int) $outbox->markUnknownOutcome($item, $moment, $now);
                }

                if ($failures > 0) {
                    $metrics->increment('delivery_failed_total', ['reason' => 'unknown_outcome'], $failures);
                }

                throw $unknown;
            }

            foreach ($claimed as $item) {
                $outbox->markSent($item, $message->chatId, $message->messageId, $moment);
            }
        }

        if ($more) {
            self::dispatch($this->userId)->delay(1);
        }
    }

    /**
     * The sends of the due items, in the order of their first match: one per instant item, one per release time of the
     * held and digest items with at most `$digestMax` of them; `more` when a slot had more items than that.
     *
     * @param  Collection<int, OutboxItem>  $items  in the order of their match
     * @return array{sends: list<list<OutboxItem>>, more: bool}
     */
    private static function sends(Collection $items, int $digestMax): array
    {
        $sends = [];
        $slots = [];
        $more = false;

        foreach ($items as $item) {
            if (! $item->kind->isHeld()) {
                $sends[] = [$item];

                continue;
            }

            $slot = $item->releaseAt->getTimestamp();

            if (! isset($slots[$slot])) {
                $slots[$slot] = count($sends);
                $sends[] = [];
            }

            if (count($sends[$slots[$slot]]) >= $digestMax) {
                $more = true;

                continue;
            }

            $sends[$slots[$slot]][] = $item;
        }

        return ['sends' => $sends, 'more' => $more];
    }
}
