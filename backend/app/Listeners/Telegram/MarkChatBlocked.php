<?php

namespace App\Listeners\Telegram;

use App\Events\Telegram\ChatUnreachable;
use App\Models\User;
use App\Services\Radar\ChatReachability;

/**
 * A send to the user was refused because the user blocked the bot or their account is gone (WP-52, section 8 row 6): the chat
 * is marked `blocked` with the reason `send_403`. Runs at once (not queued), so the queued listener of WP-46 that drops
 * the user's outbox reads the stored state. A user who is gone is skipped; an event for a chat already blocked changes
 * nothing.
 */
final readonly class MarkChatBlocked
{
    public function __construct(private ChatReachability $chat) {}

    public function handle(ChatUnreachable $event): void
    {
        $user = User::query()->find($event->userId);

        if ($user !== null) {
            $this->chat->markBlocked($user, 'send_403');
        }
    }
}
