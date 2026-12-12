<?php

namespace App\Telegram\Handlers;

use App\Telegram\Handlers\Contracts\MessageHandler;
use App\Telegram\Replies\NotUnderstoodReply;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The message fallback (WP-52, section 7 rows 3–5): a private message no handler took. Texts and voices are WP-55's
 * (`FreeTextQuery`, `VoiceQuery`); its interim answer to a text is gone.
 *
 * - A message with user content — a photo, sticker, animation, video, video note, audio, document, location, venue,
 *   poll, dice; a contact while no handler takes it (BOT-057): `NotUnderstoodReply`, at most
 *   `bot.limits.out_of_scope_per_minute` a user and minute (`bot:{user id}:out_of_scope`), decided once per ledger row
 *   so a retry neither counts again nor loses the reply it was allowed. Nothing of the content is read.
 * - A service message without user content (`write_access_allowed`, a pinned message): nothing.
 */
final class NonTextMessageHandler implements MessageHandler
{
    public function handle(BotContext $ctx, IncomingUpdate $update): array
    {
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
