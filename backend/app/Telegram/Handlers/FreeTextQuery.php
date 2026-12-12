<?php

namespace App\Telegram\Handlers;

use App\Jobs\Telegram\ParseUserQuery;
use App\Telegram\Handlers\Contracts\MessageHandler;
use App\Telegram\Replies\QueueJob;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;

/**
 * The text handler of the router (WP-55, BOT-054, BOT-055; BR-BOT-051): a private text that is no command of this bot
 * and no awaited input (the wizard's typed amount wins, WP-54) — forwarded or not, `650` included — is a search
 * description. The handler only queues `ParseUserQuery` on the `llm` queue (`QueueJob`, once per ledger row) and
 * answers nothing itself, so the webhook's job never waits for a language model.
 *
 * - Registered with the radar mark: while `radar.creation_enabled` is off the router answers `bot.radar.soon` and no
 *   phrase is queued (DEC-51). The per-user limit `bot.limits.free_text_per_hour` is the router's.
 * - A text that starts with `/` — a command to another bot, or a name the command pattern refuses (`/start2`) — is not
 *   a query: nothing (WP-52's rule).
 * - Edited messages are not handled: the router reads `message` only.
 */
final class FreeTextQuery implements MessageHandler
{
    public function handle(BotContext $ctx, IncomingUpdate $update): array
    {
        $text = $update->text();

        if ($text === null || trim($text) === '' || str_starts_with($text, '/') || $ctx->messageId === null) {
            return [];
        }

        return [new QueueJob(new ParseUserQuery($ctx->user, $ctx->chatId, $ctx->messageId, $ctx->locale, $text))];
    }
}
