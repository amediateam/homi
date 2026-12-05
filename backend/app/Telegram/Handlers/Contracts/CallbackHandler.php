<?php

namespace App\Telegram\Handlers\Contracts;

use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Updates\BotContext;

/**
 * The handler of one callback action (WP-51), registered with `HandlerRegistry::callback()`. `accepts()` validates the
 * arguments without a side effect; a payload it refuses goes to the stale-button handler.
 */
interface CallbackHandler
{
    public function accepts(BotContext $ctx, CallbackPayload $payload): bool;

    /** @return list<object> the replies, in order */
    public function handle(BotContext $ctx, CallbackPayload $payload): array;
}
