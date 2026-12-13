<?php

namespace App\Enums\Delivery;

/** The state of a delivered card (WP-53): sent, or a send Telegram refused for good; WP-57 adds the edit states. */
enum CardMessageState: string
{
    case Sent = 'sent';
    case Failed = 'failed';
    case EditedWithdrawn = 'edited_withdrawn';
    case EditedTakedown = 'edited_takedown';
    case EditFailed = 'edit_failed';
    case WithdrawPending = 'withdraw_pending';
}
