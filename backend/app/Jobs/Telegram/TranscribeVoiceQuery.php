<?php

namespace App\Jobs\Telegram;

use App\Exceptions\Parsing\LlmUnavailable;
use App\Models\User;
use App\Services\Parsing\LlmGateway;
use App\Services\Parsing\LlmTask;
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
 *   message does nothing (`ParseUserQuery::firstRun()`), nothing while radars are off (DEC-51).
 * - No transcription provider configured: the not-understood reply, and nothing is downloaded.
 * - Otherwise `getFile`; a size above `bot.voice.max_bytes` there answers `voice.too_long` without a download. The bytes
 *   are downloaded into memory inside `handle()` (`TelegramBot::downloadFile()`, the file address is never built here),
 *   checked against the size again, transcribed through `LlmGateway::transcribe()` and dropped; nothing is written to a
 *   disk. The transcript goes through `QueryParser` like a typed query (`UserQueryAnswer`), so the 👌 goes on the voice.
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

    public function handle(UserQueryAnswer $answer, LlmGateway $gateway, TelegramBot $bot): void
    {
        if (! ParseUserQuery::firstRun($this->user, $this->messageId) || Config::get('radar.creation_enabled') !== true) {
            return;
        }

        $ctx = $answer->context($this->user, $this->chatId, $this->messageId, $this->locale);
        $log = ['seconds' => $this->seconds];

        if (! $gateway->configured(LlmTask::voice(), 'transcription')) {
            $answer->notUnderstood($ctx, 'voice', LlmUnavailable::NOT_CONFIGURED, $log);

            return;
        }

        try {
            $file = $bot->getFile(['file_id' => $this->fileId]);
            $size = is_int($file['file_size'] ?? null) ? $file['file_size'] : null;
            $path = is_string($file['file_path'] ?? null) && $file['file_path'] !== '' ? $file['file_path'] : null;

            if ($size !== null && $size > VoiceQuery::maxBytes()) {
                $answer->reply($ctx, VoiceQuery::tooLong($ctx->locale), 'voice', 'too_long', $log);

                return;
            }

            if ($path === null) {
                $answer->notUnderstood($ctx, 'voice', 'file_unavailable', $log);

                return;
            }

            $bytes = $bot->downloadFile($path);

            if (strlen($bytes) > VoiceQuery::maxBytes()) {
                $answer->reply($ctx, VoiceQuery::tooLong($ctx->locale), 'voice', 'too_long', $log);

                return;
            }

            $transcript = $gateway->transcribe(LlmTask::voice(), $bytes, $this->mime, (float) $this->seconds);
            unset($bytes);
        } catch (LlmUnavailable $unavailable) {
            $answer->notUnderstood($ctx, 'voice', $unavailable->reason, $log);

            return;
        } catch (Throwable $failure) {
            $reason = $failure instanceof TelegramException ? 'file_unavailable' : 'error';
            $answer->notUnderstood($ctx, 'voice', $reason, [...$log, 'exception_class' => $failure::class]);

            return;
        }

        $answer->answer($ctx, $transcript, 'voice', $log);
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('bot.query.failed', ['kind' => 'voice', 'exception_class' => $exception === null ? null : $exception::class]);
    }
}
