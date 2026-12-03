<?php

namespace App\Enums\Analytics;

/**
 * Where a user pressed what the action log records (WP-47): the Mini App, or the bot (WP-53, WP-58). Stored in
 * `user_action_log.channel`.
 */
enum ActionChannel: string
{
    case App = 'app';
    case Bot = 'bot';
}
