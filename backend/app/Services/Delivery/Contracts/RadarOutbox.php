<?php

namespace App\Services\Delivery\Contracts;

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
     * (`ineligible`) or that the user received already (`duplicate`), and one whose earlier claim went stale while it
     * was handed to the sender (`unknown_outcome`: it may have left, so it is never sent again). `$now` is the moment
     * of the claim, now by default; the items of one digest pass one moment, so an item the claim moves keeps one release
     * time with the others.
     */
    public function claim(OutboxItem $item, ?CarbonImmutable $now = null): bool;

    /**
     * The claimed items are handed to the sender now: called right before `sendCard()` or `sendDigest()`, for every
     * item of the send in one statement. From then on a claim that goes stale has an unknown outcome.
     *
     * @param  list<OutboxItem>  $items
     */
    public function markSending(array $items): void;

    /**
     * The send of the claimed item ended in a way that does not say whether the message left (an exception other than
     * `SendFailed`): it fails for good as `unknown_outcome` and keeps its claim in the ledger, so it never leaves twice.
     */
    public function markUnknownOutcome(OutboxItem $item, ?CarbonImmutable $now = null): void;

    /** The claimed item was sent as the message. */
    public function markSent(OutboxItem $item, int $chatId, int $messageId): void;

    /**
     * The send of the claimed item failed: for good, or for now, with a back-off and an attempt counted. `$now` is the
     * moment of the failure, now by default; the items of one digest pass one moment, so they keep one release time.
     */
    public function markFailed(OutboxItem $item, string $reason, bool $permanent, ?CarbonImmutable $now = null): void;

    /**
     * Pacing: release the claimed item again `$seconds` after `$now` (now by default); no attempt is counted. The items
     * of one digest pass one moment, so they keep one release time.
     */
    public function defer(OutboxItem $item, int $seconds, ?CarbonImmutable $now = null): void;
}
