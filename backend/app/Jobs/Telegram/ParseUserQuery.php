<?php

namespace App\Jobs\Telegram;

use App\Models\User;
use App\Telegram\Handlers\UserQueryAnswer;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A typed query of the bot (WP-55, BOT-054, BOT-055), dispatched by `FreeTextQuery` on the `llm` queue: parsed by
 * `QueryParser` and answered by `UserQueryAnswer` — the review, or the not-understood reply on any refusal.
 *
 * - The payload is what the answer needs and no more: the user (as its id), the chat, the message, the locale and the
 *   text. It is encrypted (`ShouldBeEncrypted`), and the job is tried once: the user gets the not-understood reply
 *   instead of a retry. A user deleted meanwhile drops the job (`$deleteWhenMissingModels`).
 * - It bears a second dispatch of the same message (`QueueJob`): the first run takes the mark
 *   `bot:query:<user>:<message>` for an hour, a later one does nothing.
 * - While `radar.creation_enabled` is off (DEC-51) a job queued before the switch sends nothing and calls no model.
 * - `failed()` logs the exception's class only: nothing was written that it would have to remove.
 */
final class ParseUserQuery implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public const string QUEUE = 'llm';

    public int $tries = 1;

    public int $timeout = 50;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public readonly User $user,
        #[\SensitiveParameter] public readonly int $chatId,
        public readonly int $messageId,
        public readonly string $locale,
        #[\SensitiveParameter] public readonly string $text,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function handle(UserQueryAnswer $answer): void
    {
        if (! self::firstRun($this->user, $this->messageId) || Config::get('radar.creation_enabled') !== true) {
            return;
        }

        $answer->answer($answer->context($this->user, $this->chatId, $this->messageId, $this->locale), $this->text, 'text');
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('bot.query.failed', ['kind' => 'text', 'exception_class' => $exception === null ? null : $exception::class]);
    }

    /** Whether this is the first run for the user's message: a second dispatch of it does nothing. */
    public static function firstRun(User $user, int $messageId): bool
    {
        return Cache::add('bot:query:'.$user->id.':'.$messageId, 1, 3600);
    }
}
