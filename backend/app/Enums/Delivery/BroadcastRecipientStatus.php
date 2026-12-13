<?php

namespace App\Enums\Delivery;

enum BroadcastRecipientStatus: string
{
    case Pending = 'pending';
    case Sending = 'sending';
    case Sent = 'sent';
    case Blocked = 'blocked';
    case Failed = 'failed';
    case Skipped = 'skipped';
    case Unknown = 'unknown';
}
