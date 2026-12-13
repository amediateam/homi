<?php

namespace App\Telegram\Handlers;

use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Updates\BotContext;

/** Dispatches commands without a registered handler to the unknown-command reply (WP-52, BR-BOT-006). */
final readonly class CommandFallback implements CommandHandler
{
    public function __construct(private UnknownCommandHandler $unknown) {}

    public function handle(BotContext $ctx, string $payload): array
    {
        return $this->unknown->handle($ctx, $payload);
    }
}
