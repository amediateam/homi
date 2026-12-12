<?php

namespace App\Telegram\Handlers;

use App\Jobs\Telegram\TranscribeVoiceQuery;
use App\Telegram\Handlers\Contracts\MessageHandler;
use App\Telegram\Rendering\WizardFrame;
use App\Telegram\Replies\QueueJob;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Support\Facades\Config;

/**
 * The voice handler of the router (WP-55, BOT-056; Q-BOT-005): a voice message is a spoken search description.
 *
 * - Without a duration (or 0), longer than `bot.voice.max_seconds` (60), or larger than `bot.voice.max_bytes`
 *   (384 KiB) by the size Telegram gave: `voice.too_long`, and nothing is queued or downloaded.
 * - Otherwise `TranscribeVoiceQuery` is queued on the `llm` queue (`QueueJob`, once per ledger row); it downloads,
 *   transcribes and answers.
 * - Registered with the radar mark (DEC-51), like the text handler; the per-user limit `bot.limits.voice_per_hour` is
 *   the router's. A video note or an audio file is not a voice: WP-52's message fallback answers those.
 */
final class VoiceQuery implements MessageHandler
{
    public function handle(BotContext $ctx, IncomingUpdate $update): array
    {
        $voice = $update->voice();

        if ($voice === null || $ctx->messageId === null) {
            return [];
        }

        if ($voice['duration'] <= 0 || $voice['duration'] > self::maxSeconds() || ($voice['file_size'] !== null && $voice['file_size'] > self::maxBytes())) {
            return [self::tooLong($ctx->locale)];
        }

        return [new QueueJob(new TranscribeVoiceQuery($ctx->user, $ctx->chatId, $ctx->messageId, $ctx->locale, $voice['file_id'], $voice['duration'], $voice['mime_type']))];
    }

    /** The reply to a voice above the limits: `voice.too_long` with the longest duration taken. */
    public static function tooLong(string $locale): SendMessage
    {
        return new SendMessage(WizardFrame::text('voice.too_long', $locale, ['seconds' => (string) self::maxSeconds()]));
    }

    public static function maxSeconds(): int
    {
        return max(1, Config::integer('bot.voice.max_seconds', 60));
    }

    public static function maxBytes(): int
    {
        return max(1, Config::integer('bot.voice.max_bytes', 393_216));
    }
}
