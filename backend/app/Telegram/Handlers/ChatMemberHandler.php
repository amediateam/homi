<?php

namespace App\Telegram\Handlers;

use App\Events\Telegram\ChatUnreachable;
use App\Services\Radar\ChatReachability;
use App\Telegram\Handlers\Contracts\MessageHandler;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;

/**
 * `my_chat_member` of a private chat (WP-52, section 8 rows 3 and 4): `kicked` — the user blocked the bot — marks the
 * chat `blocked` (`user_blocked`) and then raises `ChatUnreachable`, so WP-46 drops the user's unsent deliveries;
 * `member` — the user unblocked it — marks it `active`. Any other status changes nothing. Sends nothing; the router reaches
 * it only for a user it already knows, so it never creates one.
 */
final readonly class ChatMemberHandler implements MessageHandler
{
    public function __construct(private ChatReachability $chat) {}

    public function handle(BotContext $ctx, IncomingUpdate $update): array
    {
        match ($update->memberStatus()) {
            'kicked' => $this->blocked($ctx),
            'member' => $this->chat->markActive($ctx->user),
            default => null,
        };

        return [];
    }

    private function blocked(BotContext $ctx): void
    {
        $this->chat->markBlocked($ctx->user, 'user_blocked');
        ChatUnreachable::dispatch($ctx->user->id);
    }
}
