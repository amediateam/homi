<?php

namespace App\Telegram\Handlers\Contracts;

use App\Telegram\Updates\BotContext;

/**
 * A handler of one command of the bot (WP-51), registered with `HandlerRegistry::command()` — or the command fallback
 * (`commandFallback()`), which reads the command's name from `$ctx->update->command()`. Written against the target
 * state: a retried update runs it again, and a second run changes nothing.
 */
interface CommandHandler
{
    /**
     * @param  string  $payload  the text after the command, trimmed ('' when none)
     * @return list<object> the replies, in order (executed by the responder of part B of WP-51)
     */
    public function handle(BotContext $ctx, string $payload): array;
}
