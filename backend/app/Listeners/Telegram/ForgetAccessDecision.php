<?php

namespace App\Listeners\Telegram;

use App\Events\Telegram\ChatReachabilityChanged;
use App\Models\User;
use App\Services\Access\AccessGate;

/**
 * The user's chat with the bot changed (WP-52): the access gate's cached decision (two seconds, WP-40) is dropped, so
 * a Mini App waiting for the chat (an access gate that requires it, the `no_chat` retry of TMA-033) sees the change at
 * once.
 */
final readonly class ForgetAccessDecision
{
    public function __construct(private AccessGate $gate) {}

    public function handle(ChatReachabilityChanged $event): void
    {
        $user = new User;
        $user->id = $event->userId;

        $this->gate->forget($user);
    }
}
