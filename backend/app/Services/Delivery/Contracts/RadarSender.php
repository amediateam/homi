<?php

namespace App\Services\Delivery\Contracts;

use App\Exceptions\Delivery\SendDeferred;
use App\Exceptions\Delivery\SendFailed;
use App\Models\User;
use App\Services\Delivery\OutboxItem;
use App\Services\Delivery\SentMessage;

/**
 * What the bot's sending package implements (WP-57): one card for an instant item, one digest message for the held and
 * digest items of one release time. The items given are claimed already; the sender neither claims nor marks them.
 * `App\Services\Delivery\NullRadarSender` is bound until WP-57. The delivery job marks every item of the call by
 * what the call ended in, so an implementation keeps to these rules (at most once, DEC-114):
 *
 * 1. `SendFailed` and its subclass `SendDeferred` mean that no message left. Throw them only for a refusal before
 *    anything was sent, or for a Telegram answer that says the message was not delivered: `400` and `403` as
 *    `SendFailed` (permanent where no retry mends it: the user blocked the bot, the chat is gone), `429` with
 *    `retry_after` (and the sender's own pacing) as `SendDeferred` with the seconds to wait. A transient `SendFailed`
 *    releases the ledger claim and sends the item again, so throwing it after the message may have left sends it twice.
 * 2. A timeout, a `5xx` or a dropped connection after the request was written does not say whether the message left:
 *    it is any other exception, never `SendFailed`, and never a transient one.
 * 3. No internal retry of a call that may have reached Telegram (no `Http::retry()` on a timeout or a `5xx`); retry
 *    only a failure before any byte of the request was sent.
 * 4. One call is one message: a digest is never split into several messages (a text over 4 096 characters, a media
 *    group and a text) — it is cut to fit one. The returned `SentMessage` names that one message.
 * 5. Return normally only with the chat and message id of a message Telegram accepted.
 * 6. `SendFailed::$reason` is a short code of at most 32 characters (`radar_outbox.fail_reason`), never Telegram's
 *    description text, which may quote the user or the listing.
 * 7. An HTTP timeout well under the job's 50 s, so a hung call ends as an unknown outcome before the job's timeout.
 *
 * Any other throwable fails every item of the call for good as `unknown_outcome`: its ledger claim stays (the listing
 * counts as delivered), it is never retried, and the job fails for the failed-jobs record.
 */
interface RadarSender
{
    /**
     * @throws SendFailed no message left (see the class)
     * @throws SendDeferred no message left; try again after `retryIn` seconds
     */
    public function sendCard(User $user, OutboxItem $item): SentMessage;

    /**
     * @param  list<OutboxItem>  $items  the held and digest items of one release time, in the order of their match
     *
     * @throws SendFailed no message left (see the class)
     * @throws SendDeferred no message left; try again after `retryIn` seconds
     */
    public function sendDigest(User $user, array $items): SentMessage;
}
