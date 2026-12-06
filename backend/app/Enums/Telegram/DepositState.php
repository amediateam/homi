<?php

namespace App\Enums\Telegram;

/** Whether a listing asks for a deposit (WP-53, fix of LB-BOT-004): the card prints its own row, nothing for `Unknown`. */
enum DepositState: string
{
    case Required = 'required';
    case NotRequired = 'not_required';
    case Unknown = 'unknown';
}
