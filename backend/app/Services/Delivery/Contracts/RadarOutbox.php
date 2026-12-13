<?php

namespace App\Services\Delivery\Contracts;

use App\Exceptions\Delivery\ClaimBlocked;
use App\Models\User;
use App\Services\Delivery\OutboxItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

/**
 * The radar outbox as the delivery job sees it (WP-46): the seam between HOMI's planning and the bot's sender (WP-57).
 * An item is "pending" while it is neither sent nor failed and no claim younger than `delivery.claim_timeout` holds
 * it; it is due once its release time has come. Bound to `App\Services\Delivery\DatabaseRadarOutbox`.
 */
interface RadarOutbox
{
    /**
     * The users with a due item, each once, by user id. `$now` is the database's clock (`DatabaseClock`), which the
     * caller reads, so workers whose clocks drift agree on what is due.
     *
     * @return LazyCollection<int, int>
     */
    public function dueUsers(CarbonImmutable $now): LazyCollection;

    /**
     * The user's due items, in the order of their match.
     *
     * @return Collection<int, OutboxItem>
     */
    public function dueFor(User $user, CarbonImmutable $now): Collection;

    /**
     * Claims the item for a send: true when the caller may send it now. Refuses an item that is sent, failed, freshly
     * claimed or not due; moves an item that may not leave yet without failing it or counting an attempt (the user's
     * quiet hours, the access gate, an author that cannot be checked now); fails an item that is no longer eligible
     * (`ineligible`), whose author check kept failing for a reason of its card's own (`author_unchecked`) or that the
     * user received already (`duplicate`), and one whose earlier claim went stale while it was handed to the sender
     * (`unknown_outcome`: it may have left, so it is never sent again). `$now` is the moment
     * of the claim, now by default, stored to the second as the claim's token: the marks below act only on a row still
     * claimed at that moment.
     *
     * @throws ClaimBlocked when the claim waited past `delivery.claim_lock_timeout_ms` for a lock; the row is as it was
     */
    public function claim(OutboxItem $item, ?CarbonImmutable $now = null): bool;

    /**
     * Claims the items of one send — one card, or the held and digest items of one release time — at one moment, as
     * `claim()` claims each, and answers the claimed ones in the order given. The items the claims move keep one
     * release time with each other, their group key: while the author of any of them cannot be checked, the whole send
     * waits, so a slot stays one digest. When a claim waits past `delivery.claim_lock_timeout_ms` for a lock, the
     * claims the send took already are given back (unclaimed, their release time and attempts unchanged, their ledger
     * claims released), so the slot stays whole for the next run, and `ClaimBlocked` is thrown.
     *
     * @param  list<OutboxItem>  $items
     * @return list<OutboxItem>
     *
     * @throws ClaimBlocked
     */
    public function claimSend(array $items, CarbonImmutable $now): array;

    /**
     * The claimed items are handed to the sender now: called right before `sendCard()` or `sendDigest()`, for every
     * item of the send in one statement. It stamps only the rows still claimed at `$claimedAt` (the moment the send
     * claimed them, to the second) and not stamped yet, and answers their ids: an item another run claimed again once
     * this run's claim went stale is not this run's to send. From then on a claim that goes stale has an unknown
     * outcome.
     *
     * @param  list<OutboxItem>  $items
     * @return list<int>
     */
    public function markSending(array $items, CarbonImmutable $claimedAt): array;

    /**
     * The send of the claimed item ended in a way that does not say whether the message left (an exception other than
     * `SendFailed`): it fails for good as `unknown_outcome` and keeps its claim in the ledger, so it never leaves twice.
     * Like every mark below, it acts only on a row still claimed at `$claimedAt`. Returns whether it changed the row.
     */
    public function markUnknownOutcome(OutboxItem $item, CarbonImmutable $claimedAt, ?CarbonImmutable $now = null): bool;

    /** The claimed item was sent as the message. */
    public function markSent(OutboxItem $item, int $chatId, int $messageId, CarbonImmutable $claimedAt): void;

    /**
     * The send of the claimed item failed: for good, or for now, with a back-off and an attempt counted. `$now` is the
     * moment of the failure, now by default; the items of one digest pass one moment, so they keep one release time.
     * Returns whether it changed the row.
     */
    public function markFailed(OutboxItem $item, string $reason, bool $permanent, CarbonImmutable $claimedAt, ?CarbonImmutable $now = null): bool;

    /**
     * Pacing: release the claimed item again `$seconds` after `$now` (now by default); no attempt is counted. The items
     * of one digest pass one moment, so they keep one release time.
     */
    public function defer(OutboxItem $item, int $seconds, CarbonImmutable $claimedAt, ?CarbonImmutable $now = null): void;
}
