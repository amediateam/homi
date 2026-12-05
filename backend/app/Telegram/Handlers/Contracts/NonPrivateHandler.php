<?php

namespace App\Telegram\Handlers\Contracts;

use App\Telegram\Client\TelegramBot;
use App\Telegram\Updates\IncomingUpdate;

/**
 * The one handler of updates from chats other than a private one (WP-51 step 2; WP-52 registers it with
 * `HandlerRegistry::nonPrivate()`). No user exists for such an update: the router creates none.
 */
interface NonPrivateHandler
{
    public function handle(IncomingUpdate $update, TelegramBot $bot): void;
}
