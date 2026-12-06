<?php

namespace App\Telegram\Handlers;

use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Conversations\RadarWizard\Wizard;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Updates\BotContext;

/**
 * The entries of the radar wizard (WP-54; BOT-014, BOT-036): `/new` and the button `k1:nw` (`📡 Включить радар` of the
 * welcome, every `➕ Новый радар`) start a wizard in a new message; a button gets a silent answer first and its own
 * message is not touched. Registered by part B of WP-54 (step 15), when `new` leaves `bot.interim_commands`; until then
 * only the tests register it, and production answers both with `InterimHandler`.
 */
final class NewRadarCommand implements CallbackHandler, CommandHandler
{
    public function __construct(private readonly Wizard $wizard) {}

    public function accepts(BotContext $ctx, CallbackPayload $payload): bool
    {
        return $payload->action === 'nw' && $payload->args === [];
    }

    /** @param  string|CallbackPayload  $payload  the command's text, or the pressed `k1:nw` */
    public function handle(BotContext $ctx, string|CallbackPayload $payload): array
    {
        $replies = $this->wizard->start($ctx);

        return $payload instanceof CallbackPayload ? [new SilentAnswer, ...$replies] : $replies;
    }
}
