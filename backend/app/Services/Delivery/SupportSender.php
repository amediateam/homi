<?php

namespace App\Services\Delivery;

use App\Enums\Telegram\TelegramBotKey;
use App\Exceptions\Delivery\SendDeferred;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\Exceptions\TooManyRequests;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramException;
use Closure;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use RuntimeException;
use Throwable;

/**
 * Paced, deduplicated outbound transport for the support bot. Stores non-numeric send records in cache before each HTTP
 * call so retries never duplicate a send with an unknown outcome and Redis/array stores behave identically (Y1), avoids
 * leaking pacer slots when a send record refuses the call (Y4), isolates `leaveChat` from the circuit breaker (Y3), and
 * bounds work within the webhook job's execution budget.
 */
#[Scoped]
final class SupportSender
{
    /** Outlives the webhook job's 10-minute retry window. */
    private const int ATTEMPT_TTL = 3600;

    /** Leaves headroom inside the 25-second job timeout so late sends defer cleanly. */
    private const int JOB_BUDGET_NANOSECONDS = 23_000_000_000;

    /** Retry delay when support bot credentials are incomplete. */
    private const int UNCONFIGURED_RETRY_SECONDS = 300;

    /** Send-record marker written before HTTP and kept after an ambiguous outcome (Y1). */
    private const string MARKER_AMBIGUOUS = 'ambiguous';

    /** Send-record marker kept after a definite 400 BadRequest refusal (Y5). */
    private const string MARKER_BAD_REQUEST = 'bad_request';

    /** Non-numeric prefix for confirmed sent message ids so Redis never turns them into mismatched types (Y1). */
    private const string MARKER_SENT_PREFIX = 'sent:';

    private ?int $deadline = null;

    public function __construct(private readonly TelegramPacer $pacer) {}

    /** @param  Closure(): void  $work */
    public function withinBudget(Closure $work): void
    {
        $previous = $this->deadline;
        $this->deadline = hrtime(true) + self::JOB_BUDGET_NANOSECONDS;

        try {
            $work();
        } finally {
            $this->deadline = $previous;
        }
    }

    public function message(string $step, #[\SensitiveParameter] int $chatId, string $text): ?int
    {
        return $this->send($step, $chatId, 'sendMessage', static fn (TelegramBot $bot): mixed => $bot->sendMessage([
            'chat_id' => $chatId, 'text' => $text, 'parse_mode' => 'HTML',
        ])['message_id'] ?? null);
    }

    public function copy(string $step, #[\SensitiveParameter] int $chatId, #[\SensitiveParameter] int $source, int $message): ?int
    {
        return $this->send($step, $chatId, 'copyMessage', static fn (TelegramBot $bot): int => $bot->copyMessage($chatId, $source, $message));
    }

    /**
     * Leaves a non-private chat without ever feeding the circuit breaker (Y3): a 4xx answer is caught and recorded as
     * nothing, with no retry, so the update finishes `done`.
     */
    public function leave(string $step, #[\SensitiveParameter] int $chatId): void
    {
        $this->send(
            $step,
            $chatId,
            'leaveChat',
            static fn (TelegramBot $bot): int => (int) $bot->leaveChat(['chat_id' => $chatId]),
            feedBreaker: false,
            ignoreClientErrors: true,
        );
    }

    /** @param  Closure(TelegramBot): mixed  $call */
    private function send(
        string $step,
        #[\SensitiveParameter] int $chatId,
        string $method,
        Closure $call,
        bool $feedBreaker = true,
        bool $ignoreClientErrors = false,
    ): ?int {
        $key = 'support:send:'.hash('sha256', $step.':'.$chatId);
        $record = self::parseRecord(Cache::get($key));

        if ($record !== null) {
            if ($record === self::MARKER_BAD_REQUEST) {
                if ($ignoreClientErrors) {
                    return null;
                }

                throw new BadRequest($method, 'Telegram refused the request', 400);
            }

            return is_int($record) ? $record : null;
        }

        $requestSeconds = max(1, min(Config::integer('telegram.http.timeout'), Config::integer('telegram.http.retry_budget')));

        if ($this->deadline !== null && hrtime(true) + $requestSeconds * 1_000_000_000 >= $this->deadline) {
            throw new SendDeferred(1);
        }

        $pacer = $this->pacer->forBot(TelegramBotKey::Support);
        $decision = null;
        $client = TelegramBot::fromConfig(TelegramBotKey::Support)->client()->forPacedSend(
            static function () use ($pacer, $chatId, $key, &$decision): void {
                if (! Cache::add($key, self::MARKER_AMBIGUOUS, self::ATTEMPT_TTL)) {
                    throw new SendDeferred(1);
                }

                try {
                    $decision = $pacer->reserve($chatId);
                } catch (Throwable $failure) {
                    Cache::forget($key);

                    throw $failure;
                }

                if (! $decision->allowed) {
                    Cache::forget($key);

                    throw new SendDeferred($decision->retryIn);
                }
            },
        );

        try {
            $sent = $call(new TelegramBot($client));
        } catch (TelegramException $failure) {
            $this->handleFailure($failure, $pacer, $decision, $key, $feedBreaker, $ignoreClientErrors);

            return null;
        }

        if ($decision !== null) {
            $pacer->succeeded($decision);
        }

        if (! is_int($sent) || $sent <= 0) {
            return null;
        }

        if (! Cache::put($key, self::MARKER_SENT_PREFIX.$sent, self::ATTEMPT_TTL)) {
            throw new RuntimeException('The support send result could not be saved.');
        }

        return $sent;
    }

    /**
     * Parses a cached send record identically across array and Redis stores (Y1), handling both non-numeric markers
     * (`sent:<id>`, `ambiguous`, `bad_request`) and numeric ints or strings from earlier deployments.
     */
    private static function parseRecord(mixed $value): int|string|null
    {
        if ($value === self::MARKER_AMBIGUOUS || $value === self::MARKER_BAD_REQUEST) {
            return $value;
        }

        if (is_int($value)) {
            return $value > 0 ? $value : self::MARKER_AMBIGUOUS;
        }

        if (! is_string($value)) {
            return null;
        }

        $prefixed = str_starts_with($value, self::MARKER_SENT_PREFIX);
        $numeric = $prefixed ? substr($value, strlen(self::MARKER_SENT_PREFIX)) : $value;

        if (! $prefixed && $numeric === '0') {
            return self::MARKER_AMBIGUOUS;
        }

        if (preg_match('/^[1-9]\d{0,18}$/D', $numeric) === 1 && filter_var($numeric, FILTER_VALIDATE_INT) !== false) {
            return (int) $numeric;
        }

        return null;
    }

    private function handleFailure(
        TelegramException $failure,
        TelegramPacer $pacer,
        ?PaceDecision $decision,
        string $key,
        bool $feedBreaker,
        bool $ignoreClientErrors,
    ): void {
        if ($failure->configurationMissing) {
            throw new SendDeferred(self::UNCONFIGURED_RETRY_SECONDS);
        }

        $code = $failure->errorCode;

        if ($ignoreClientErrors && $code !== null && $code >= 400 && $code < 500) {
            return;
        }

        if ($failure instanceof ChatUnreachable || $failure instanceof BadRequest) {
            if ($decision !== null) {
                $pacer->succeeded($decision);
            }

            if ($failure instanceof ChatUnreachable) {
                Cache::forget($key);
                throw $failure;
            }

            Cache::put($key, self::MARKER_BAD_REQUEST, self::ATTEMPT_TTL);

            throw $failure;
        }

        $retry = $failure instanceof TooManyRequests ? $failure->retryAfter() : null;

        if ($feedBreaker) {
            $pacer->recordFailure($retry, $decision);
        }

        if ($code === null || $code === 408 || $code >= 500 || $code < 400) {
            return;
        }

        Cache::forget($key);

        if ($retry !== null) {
            throw new SendDeferred($retry);
        }

        throw $failure;
    }
}
