<?php

namespace App\Telegram\Handlers;

use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Config;

/**
 * A command of this bot without a handler of its own (WP-52, dispatch row 2): a name in `bot.interim_commands` goes to
 * `InterimHandler`; any other is an unknown command for `UnknownCommandHandler` (nothing while `bot.dev027` is off,
 * BR-BOT-006). A registered command never reaches it (row 1 wins).
 */
final readonly class CommandFallback implements CommandHandler
{
    public function __construct(private InterimHandler $interim, private UnknownCommandHandler $unknown) {}

    public function handle(BotContext $ctx, string $payload): array
    {
        $name = $ctx->update->command()['name'] ?? '';
        $interim = Config::get('bot.interim_commands');

        if (is_array($interim) && in_array($name, $interim, true)) {
            return $this->interim->handle($ctx, $payload);
        }

        return $this->unknown->handle($ctx, $payload);
    }
}
