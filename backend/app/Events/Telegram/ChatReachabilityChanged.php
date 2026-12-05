<?php

namespace App\Events\Telegram;

use App\Enums\Identity\BotChatState;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * `users.bot_chat_state` changed (WP-52, `ChatReachability`): raised once per real change — ten refusals of one chat
 * change it once and raise one event. `reason` is why a chat became `blocked` (`user_blocked`: a `my_chat_member`
 * kick; `send_403`: a refused send), null for `active`. Carries the internal user id only, never a Telegram id.
 */
final class ChatReachabilityChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly int $userId, public readonly BotChatState $state, public readonly ?string $reason = null) {}
}
