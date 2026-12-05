<?php

namespace App\Telegram\Handlers;

use App\Enums\Telegram\UpdateKind;
use App\Telegram\Handlers\Contracts\MessageHandler;
use App\Telegram\Replies\NotUnderstoodReply;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The message fallback (WP-52, section 7 rows 2–5): a private message no handler took.
 *
 * - A text that starts with `/` (a command to another bot, which the router passes on as text): nothing.
 * - Any other text, forwarded or not (BOT-055 until WP-55): `NotUnderstoodReply` every time; only the router's
 *   per-user limits apply.
 * - A message with other user content — a photo, sticker, animation, video, video note, audio, document, location,
 *   venue, poll, dice; a voice or a contact while no handler takes them (BOT-057): the same reply, at most
 *   `bot.limits.out_of_scope_per_minute` a user and minute (`bot:{user id}:out_of_scope`), decided once per ledger row
 *   so a retry neither counts again nor loses the reply it was allowed. Nothing of the content is read.
 * - A service message without user content (`write_access_allowed`, a pinned message): nothing.
 */
final class NonTextMessageHandler implements MessageHandler
{
    public function handle(BotContext $ctx, IncomingUpdate $update): array
    {
        if ($update->kind() === UpdateKind::Text) {
            return str_starts_with((string) $update->text(), '/') ? [] : [NotUnderstoodReply::for($ctx->locale)];
        }

        if (! $update->hasUserContent() || ! $this->allows($ctx)) {
            return [];
        }

        return [NotUnderstoodReply::for($ctx->locale)];
    }

    private function allows(BotContext $ctx): bool
    {
        $memo = $ctx->ledgerRowId === null ? null : 'bot:out_of_scope:row:'.$ctx->ledgerRowId;
        $known = $memo === null ? null : Cache::get($memo);

        if (is_bool($known)) {
            return $known;
        }

        $allowed = RateLimiter::hit('bot:'.$ctx->user->id.':out_of_scope', 60) <= Config::integer('bot.limits.out_of_scope_per_minute', 1);

        if ($memo !== null) {
            Cache::put($memo, $allowed, 3600);
        }

        return $allowed;
    }
}
