<?php

namespace App\Telegram\Handlers;

use App\Events\Telegram\ChatUnreachable as ChatUnreachableEvent;
use App\Exceptions\Parsing\LlmInvalidOutput;
use App\Exceptions\Parsing\LlmUnavailable;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\User;
use App\Services\Parsing\QueryParser;
use App\Services\Search\FilterRejected;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Conversations\RadarWizard\FreeTextReview;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\NotUnderstoodReply;
use App\Telegram\Replies\Reply;
use App\Telegram\Replies\Responder;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * The answer to a typed or spoken query (WP-55, BOT-054 … BOT-056), given by the jobs of the `llm` queue
 * (`ParseUserQuery`, `TranscribeVoiceQuery`) outside the ledger's order: they build the bot's context without a ledger
 * row (`context()`), so the responder counts nothing and every run begins its own conversation.
 *
 * - Understood (`QueryParser`, then `FreeTextReview`): the review is built first, then the reaction 👌 goes on the
 *   user's message (BR-BOT-052; best effort — a refused reaction is logged by its class and the review still goes),
 *   then the review as a new message.
 * - Not understood, and every refusal — no provider configured, the feature off, the cap, a timeout, a provider error,
 *   an answer outside the schema, the reference data down, a filter the normaliser refuses, any other failure — the
 *   not-understood reply TXT-BOT-043 with `➕ Новый радар` and the support button, no reaction, never `bot.common.error`,
 *   no retry.
 *
 * Never throws. One log line per query, `bot.query.answered`: the kind (`text` or `voice`), the outcome, the reason of a
 * refusal, the internal user id and, for a voice, its duration — never the text, the transcript, a place or a Telegram
 * id. A send the chat refuses raises `ChatUnreachable`; any other failed send is logged by its class.
 */
final readonly class UserQueryAnswer
{
    public const string REACTION = '👌';

    /** The per-user counter of model-bound queries (`bot.limits.queries_per_day`), followed by the internal user id. */
    public const string DAILY_KEY = 'bot:query:day:';

    /** The window of the daily counter, in seconds. */
    public const int DAILY_WINDOW = 86_400;

    public function __construct(
        private QueryParser $parser,
        private FreeTextReview $review,
        private Responder $responder,
        private TelegramBot $bot,
    ) {}

    /** The bot's context of the user's message, for a job: the user, the locale, the chat and the message, no ledger row. */
    public function context(User $user, #[\SensitiveParameter] int $chatId, int $messageId, string $locale): BotContext
    {
        $update = IncomingUpdate::fromArray([
            'message' => [
                'message_id' => $messageId,
                'chat' => ['id' => $chatId, 'type' => 'private'],
                'from' => ['id' => (int) $user->telegram_user_id],
            ],
        ], null);

        return new BotContext(
            user: $user,
            locale: $locale,
            chatId: $chatId,
            messageId: $messageId,
            updateId: null,
            callbackQueryId: null,
            update: $update,
            bot: $this->bot,
        );
    }

    /**
     * Whether the user has used up the queries to a language model of the window (`bot.limits.queries_per_day`, text
     * and voice together, 40; a `RateLimiter` window of a day from the first counted query, keyed by the internal user
     * id). The jobs ask it before any download or call, and count a query with `countQuery()` only when it goes to the
     * gateway. Over the limit: the query's log line with `daily_limit`, and `bot.common.slow_down` once per window.
     *
     * @param  array<string, int|string>  $log
     */
    public function overDailyLimit(BotContext $ctx, string $kind, array $log = []): bool
    {
        $key = self::dailyKey($ctx->user->id);

        if (! RateLimiter::tooManyAttempts($key, max(1, Config::integer('bot.limits.queries_per_day', 40)))) {
            return false;
        }

        self::log($ctx, $kind, 'dropped', 'daily_limit', $log);

        if (Cache::add(self::dailyNoticeKey($ctx->user->id), 1, max(1, RateLimiter::availableIn($key)))) {
            $this->send($ctx, [new SendMessage(BotText::get('common.slow_down', [], $ctx->locale))]);
        }

        return true;
    }

    /** Counts one query of the user to a language model in the daily window. */
    public static function countQuery(User $user): void
    {
        RateLimiter::hit(self::dailyKey($user->id), self::DAILY_WINDOW);
    }

    /** The `RateLimiter` key of the user's daily queries; erasure clears it (`ErasureService`). */
    public static function dailyKey(int $userId): string
    {
        return self::DAILY_KEY.$userId;
    }

    /** The mark of the window's one `slow_down` notice; erasure forgets it. */
    public static function dailyNoticeKey(int $userId): string
    {
        return self::dailyKey($userId).':noticed';
    }

    /**
     * Whether the job's chat is the user's own private chat (its id equals the Telegram id); otherwise one line with the
     * job's class only, and the job does nothing.
     *
     * @param  class-string  $job
     */
    public static function ownChat(User $user, #[\SensitiveParameter] int $chatId, string $job): bool
    {
        if ($user->telegram_user_id !== null && $chatId === (int) $user->telegram_user_id) {
            return true;
        }

        Log::warning('bot.query.foreign_chat', ['job' => $job]);

        return false;
    }

    /**
     * Parses the text and answers it, returning whether it was understood.
     *
     * @param  array<string, int|string>  $log  more fields of the log line (a voice's `seconds`)
     */
    public function answer(BotContext $ctx, #[\SensitiveParameter] string $text, string $kind, array $log = []): bool
    {
        $replies = null;
        $reason = null;

        try {
            $query = $this->parser->parse($text, $ctx->locale);
            $replies = $query->understood ? $this->review->replies($ctx, $query) : null;
            $reason = $query->understood ? null : 'not_understood';
        } catch (LlmUnavailable $unavailable) {
            $reason = $unavailable->reason;
        } catch (LlmInvalidOutput $invalid) {
            $reason = $invalid->reason;
        } catch (SourceUnavailable) {
            $reason = 'source_unavailable';
        } catch (FilterRejected) {
            $reason = 'filter_rejected';
        } catch (Throwable $failure) {
            $reason = 'error';
            $log['exception_class'] = $failure::class;
        }

        if ($replies === null) {
            $this->notUnderstood($ctx, $kind, $reason ?? 'not_understood', $log);

            return false;
        }

        self::log($ctx, $kind, 'understood', null, $log);

        if ($this->react($ctx)) {
            $this->send($ctx, $replies);
        }

        return true;
    }

    /**
     * The not-understood reply TXT-BOT-043, without a reaction, and the query's log line with the reason.
     *
     * @param  array<string, int|string>  $log
     */
    public function notUnderstood(BotContext $ctx, string $kind, string $reason, array $log = []): void
    {
        self::log($ctx, $kind, 'not_understood', $reason, $log);
        $this->send($ctx, [NotUnderstoodReply::for($ctx->locale)]);
    }

    /**
     * A reply that is not about the query's meaning (the voice too long or too large), and the query's log line.
     *
     * @param  array<string, int|string>  $log
     */
    public function reply(BotContext $ctx, SendMessage $reply, string $kind, string $outcome, array $log = []): void
    {
        self::log($ctx, $kind, $outcome, null, $log);
        $this->send($ctx, [$reply]);
    }

    /** The reaction 👌 on the user's message; false when the chat is gone, so nothing more is sent. */
    private function react(BotContext $ctx): bool
    {
        try {
            $this->bot->setMessageReaction([
                'chat_id' => $ctx->chatId,
                'message_id' => $ctx->messageId,
                'reaction' => [['type' => 'emoji', 'emoji' => self::REACTION]],
            ]);
        } catch (ChatUnreachable) {
            ChatUnreachableEvent::dispatch($ctx->user->id);

            return false;
        } catch (Throwable $failure) {
            Log::warning('bot.query.reaction_not_set', ['user_id' => $ctx->user->id, 'exception_class' => $failure::class]);
        }

        return true;
    }

    /** @param  list<Reply>  $replies */
    private function send(BotContext $ctx, array $replies): void
    {
        try {
            $this->responder->send($ctx, $replies);
        } catch (Throwable $failure) {
            Log::warning('bot.query.reply_not_sent', ['user_id' => $ctx->user->id, 'exception_class' => $failure::class]);
        }
    }

    /** @param  array<string, int|string>  $log */
    private static function log(BotContext $ctx, string $kind, string $outcome, ?string $reason, array $log): void
    {
        Log::info('bot.query.answered', array_filter([
            'kind' => $kind,
            'outcome' => $outcome,
            'reason' => $reason,
            'user_id' => $ctx->user->id,
            ...$log,
        ], static fn (mixed $value): bool => $value !== null));
    }
}
