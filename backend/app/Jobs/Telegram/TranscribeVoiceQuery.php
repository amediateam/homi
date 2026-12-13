<?php

namespace App\Jobs\Telegram;

use App\Exceptions\Parsing\LlmUnavailable;
use App\Models\User;
use App\Services\Parsing\LlmGateway;
use App\Services\Parsing\LlmTask;
use App\Services\Parsing\QueryParser;
use App\Services\Telegram\OggOpusDuration;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramException;
use App\Telegram\Handlers\UserQueryAnswer;
use App\Telegram\Handlers\VoiceQuery;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A spoken query of the bot (WP-55, BOT-056), dispatched by `VoiceQuery` on the `llm` queue for a voice of at most
 * `bot.voice.max_seconds` and, when Telegram gave its size, `bot.voice.max_bytes`.
 *
 * - The payload: the user (as its id), the chat, the message, the locale, the voice's `file_id`, its duration and its
 *   MIME type — never its bytes. Encrypted, tried once, dropped with a deleted user, a second dispatch of the same
 *   message does nothing (`ParseUserQuery::firstRun()`), nothing while radars are off (DEC-51), and nothing but a line
 *   with this class's name for a chat that is not the user's own.
 * - A duration of 0 (or none) or above `bot.voice.max_seconds` answers `voice.too_long`.
 * - Before anything is downloaded, the gateway is asked whether it would refuse the transcription (no provider, the
 *   voice feature `LlmVoiceQueries` off, the cap) or the parse of the transcript (`QueryParser::task()`, the text
 *   feature): any refusal answers the not-understood reply, and no `getFile` is sent. Then the user's daily queries
 *   (`UserQueryAnswer::overDailyLimit()`): over it, `slow_down` once and nothing else.
 * - `getFile` must give a `file_size` of at most `bot.voice.max_bytes`, else `voice.too_long` without a download. The
 *   bytes are downloaded into memory inside `handle()` with the same cap (`TelegramBot::downloadFile()` stops reading
 *   past it; the file address is never built here), checked against the size again, and their real length is read
 *   from the Ogg container (`OggOpusDuration`): unreadable or above `bot.voice.max_seconds`, `voice.too_long`. Only then
 *   the query counts towards the daily limit and is transcribed through `LlmGateway::transcribe()`, priced by the
 *   longest of the declared, the container's and the provider's length; the bytes are dropped and nothing is written to
 *   a disk. The transcript goes through `QueryParser` like a typed query (`UserQueryAnswer`), so the 👌 goes on the
 *   voice.
 * - A failed `getFile`, download or transcription answers the not-understood reply, with one log line and no retry.
 */
final class TranscribeVoiceQuery implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 50;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly User $user,
        #[\SensitiveParameter] public readonly int $chatId,
        public readonly int $messageId,
        public readonly string $locale,
        public readonly string $fileId,
        public readonly int $seconds,
        public readonly string $mime,
    ) {
        $this->onQueue(ParseUserQuery::QUEUE);
    }

    public function handle(UserQueryAnswer $answer, LlmGateway $gateway, TelegramBot $bot, BotEvents $events): void
    {
        if (! ParseUserQuery::firstRun($this->user, $this->messageId) || Config::get('radar.creation_enabled') !== true || ! UserQueryAnswer::ownChat($this->user, $this->chatId, self::class)) {
            return;
        }

        $events->scope($this->user, function () use ($answer, $gateway, $bot, $events): void {
            $understood = $this->transcribe($answer, $gateway, $bot);

            if ($understood !== null) {
                $events->add($this->user, 'bot_text_parsed', ['understood' => $understood ? 'yes' : 'no', 'kind' => 'voice']);
            }
        });
    }

    private function transcribe(UserQueryAnswer $answer, LlmGateway $gateway, TelegramBot $bot): ?bool
    {
        $ctx = $answer->context($this->user, $this->chatId, $this->messageId, $this->locale);
        $log = ['seconds' => $this->seconds];

        if ($this->seconds <= 0 || $this->seconds > VoiceQuery::maxSeconds()) {
            $answer->reply($ctx, VoiceQuery::tooLong($ctx->locale), 'voice', 'too_long', $log);

            return null;
        }

        $refusal = $gateway->refusal(LlmTask::voice(), 'transcription') ?? $gateway->refusal(QueryParser::task());

        if ($refusal !== null) {
            $answer->notUnderstood($ctx, 'voice', $refusal, $log);

            return false;
        }

        if ($answer->overDailyLimit($ctx, 'voice', $log)) {
            return null;
        }

        try {
            $file = $bot->getFile(['file_id' => $this->fileId]);
            $size = is_int($file['file_size'] ?? null) ? $file['file_size'] : null;
            $path = is_string($file['file_path'] ?? null) && $file['file_path'] !== '' ? $file['file_path'] : null;

            if ($size === null || $size > VoiceQuery::maxBytes()) {
                $answer->reply($ctx, VoiceQuery::tooLong($ctx->locale), 'voice', 'too_long', $log);

                return null;
            }

            if ($path === null) {
                $answer->notUnderstood($ctx, 'voice', 'file_unavailable', $log);

                return false;
            }

            $bytes = $bot->downloadFile($path, VoiceQuery::maxBytes());
            $length = OggOpusDuration::seconds($bytes);

            if (strlen($bytes) > VoiceQuery::maxBytes() || $length === null || $length > VoiceQuery::maxSeconds()) {
                $answer->reply($ctx, VoiceQuery::tooLong($ctx->locale), 'voice', 'too_long', $log);

                return null;
            }

            UserQueryAnswer::countQuery($this->user);
            $transcript = $gateway->transcribe(LlmTask::voice(), $bytes, $this->mime, max((float) $this->seconds, $length));
            unset($bytes);
        } catch (LlmUnavailable $unavailable) {
            $answer->notUnderstood($ctx, 'voice', $unavailable->reason, $log);

            return false;
        } catch (Throwable $failure) {
            $reason = $failure instanceof TelegramException ? 'file_unavailable' : 'error';
            $answer->notUnderstood($ctx, 'voice', $reason, [...$log, 'exception_class' => $failure::class]);

            return false;
        }

        return $answer->answer($ctx, $transcript, 'voice', $log);
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('bot.query.failed', ['kind' => 'voice', 'exception_class' => $exception === null ? null : $exception::class]);
    }
}
