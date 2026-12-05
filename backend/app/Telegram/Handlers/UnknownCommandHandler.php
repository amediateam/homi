<?php

namespace App\Telegram\Handlers;

use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Config;

/**
 * A command of this bot that nothing handles and that is not interim (WP-52, section 7 row 1; BOT-022): no reply
 * while `bot.dev027` is off (BR-BOT-006, the legacy behaviour); on, one message `bot.common.unknown_command`
 * (DEV-027, the fix of LB-BOT-014). Called by `CommandFallback`.
 */
final class UnknownCommandHandler implements CommandHandler
{
    public function handle(BotContext $ctx, string $payload): array
    {
        if (! Config::boolean('bot.dev027', false)) {
            return [];
        }

        return [new SendMessage(BotText::get('common.unknown_command', [], $ctx->locale))];
    }
}
