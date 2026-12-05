<?php

namespace App\Enums\Telegram;

/**
 * What the per-user limits of the bot (WP-51, SEC-REQ-010) decided for one update: handle it, drop it with the one
 * `slow_down` notice of the window, drop it (a callback still gets a silent answer), or drop it without any call (from
 * the 100th update of a minute).
 */
enum LimitVerdict: string
{
    case Pass = 'pass';
    case DropWithNotice = 'notice';
    case Drop = 'drop';
    case Silent = 'silent';
}
