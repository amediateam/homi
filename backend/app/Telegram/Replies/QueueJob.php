<?php

namespace App\Telegram\Replies;

/**
 * A queued job dispatched in its place among the replies (WP-54: the starter list after the sticker). The responder
 * dispatches it after the replies before it were sent and counts it like them, so a retry of the ledger row does not
 * dispatch it again once that count was stored; the job itself must still bear a second dispatch.
 */
final readonly class QueueJob implements Reply
{
    public function __construct(public object $job) {}
}
