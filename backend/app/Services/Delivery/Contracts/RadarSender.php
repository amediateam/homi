<?php

namespace App\Services\Delivery\Contracts;

use App\Exceptions\Delivery\SendDeferred;
use App\Exceptions\Delivery\SendFailed;
use App\Models\User;
use App\Services\Delivery\OutboxItem;
use App\Services\Delivery\SentMessage;

/**
 * What the bot's sending package implements (WP-57): one card for an instant item, one digest message for the held and
 * digest items of one release time. A send that failed throws `SendFailed` (its reason, whether it is permanent); "not
 * now" — a send limit, a `retry_after` of Telegram — throws its subclass `SendDeferred` with the seconds to wait. The
 * items given are claimed already; the sender neither claims nor marks them. `App\Services\Delivery\NullRadarSender`
 * is bound until WP-57.
 */
interface RadarSender
{
    /** @throws SendFailed */
    public function sendCard(User $user, OutboxItem $item): SentMessage;

    /**
     * @param  list<OutboxItem>  $items  the held and digest items of one release time, in the order of their match
     *
     * @throws SendFailed
     * @throws SendDeferred
     */
    public function sendDigest(User $user, array $items): SentMessage;
}
