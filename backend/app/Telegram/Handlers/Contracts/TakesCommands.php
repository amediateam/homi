<?php

namespace App\Telegram\Handlers\Contracts;

use App\Telegram\Updates\BotContext;

/**
 * An awaited-input handler that also takes commands while its input is awaited (WP-54: the typed amount, where legacy
 * reads every text as an amount, `/start` included — LB-BOT-018, BOT-042). The router asks it per command; a command
 * it does not take runs as usual.
 */
interface TakesCommands
{
    public function takesCommand(BotContext $ctx): bool;
}
