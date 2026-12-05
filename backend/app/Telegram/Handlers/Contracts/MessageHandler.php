<?php

namespace App\Telegram\Handlers\Contracts;

use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;

/**
 * The handler of a kind of private message or of the bot's membership in a chat (WP-51), registered with
 * `HandlerRegistry::message()`, or the message fallback (`messageFallback()`).
 */
interface MessageHandler
{
    /** @return list<object> the replies, in order */
    public function handle(BotContext $ctx, IncomingUpdate $update): array;
}
