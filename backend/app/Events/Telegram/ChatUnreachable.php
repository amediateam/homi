<?php

namespace App\Events\Telegram;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * The bot can no longer write to a user (WP-46 creates the class; the bot raises it later, WP-52/WP-57, on a Telegram
 * `403` or a `my_chat_member` kick, after it stored `users.bot_chat_state`). Dispatched after the commit of any open
 * transaction. WP-46's listener (stage B) deletes the user's unsent outbox rows; his radars stay as they are
 * (Q-BOT-012). It carries the internal user id only, never a Telegram id.
 */
final class ChatUnreachable implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly int $userId) {}
}
