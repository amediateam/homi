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

#[Scoped]
final class SupportSender
{
    /** Outlives the webhook job's 10-minute retry window. */
    private const int ATTEMPT_TTL = 3600;

    private ?int $deadline = null;

    public function __construct(private readonly TelegramPacer $pacer) {}

    /** @param Closure(): void $work */
    public function withinBudget(Closure $work): void
    {
        $previous = $this->deadline;
        $this->deadline = hrtime(true) + 23_000_000_000;

        try {
            $work();
        } finally {
            $this->deadline = $previous;
        }
    }

    public function message(string $step, #[\SensitiveParameter] int $chatId, string $text): ?int
    {
        return $this->send($step, $chatId, static fn (TelegramBot $bot): mixed => $bot->sendMessage([
            'chat_id' => $chatId, 'text' => $text, 'parse_mode' => 'HTML',
        ])['message_id'] ?? null);
    }

    public function copy(string $step, #[\SensitiveParameter] int $chatId, #[\SensitiveParameter] int $source, int $message): ?int
    {
        return $this->send($step, $chatId, static fn (TelegramBot $bot): int => $bot->copyMessage($chatId, $source, $message));
    }

    public function leave(string $step, #[\SensitiveParameter] int $chatId): void
    {
        $this->send($step, $chatId, static fn (TelegramBot $bot): int => (int) $bot->leaveChat(['chat_id' => $chatId]));
    }

    /** @param Closure(TelegramBot): mixed $call */
    private function send(string $step, #[\SensitiveParameter] int $chatId, Closure $call): ?int
    {
        $key = 'support:send:'.hash('sha256', $step.':'.$chatId);
        $previous = Cache::get($key);

        if (is_int($previous)) {
            return $previous > 0 ? $previous : null;
        }

        $requestSeconds = max(1, min(Config::integer('telegram.http.timeout'), Config::integer('telegram.http.retry_budget')));

        if ($this->deadline !== null && hrtime(true) + $requestSeconds * 1_000_000_000 >= $this->deadline) {
            throw new SendDeferred(1);
        }

        $pacer = $this->pacer->forBot(TelegramBotKey::Support);
        $decision = null;
        $client = TelegramBot::fromConfig(TelegramBotKey::Support)->client()->forPacedSend(
            static function () use ($pacer, $chatId, $key, &$decision): void {
                $decision = $pacer->reserve($chatId);

                if (! $decision->allowed) {
                    throw new SendDeferred($decision->retryIn);
                }

                if (! Cache::add($key, 0, self::ATTEMPT_TTL)) {
                    throw new SendDeferred(1);
                }
            },
        );

        try {
            $sent = $call(new TelegramBot($client));
        } catch (TelegramException $failure) {
            $this->handleFailure($failure, $pacer, $decision, $key);

            return null;
        }

        if ($decision !== null) {
            $pacer->succeeded($decision);
        }

        if (! is_int($sent) || $sent <= 0) {
            return null;
        }

        if (! Cache::put($key, $sent, self::ATTEMPT_TTL)) {
            throw new RuntimeException('The support send result could not be saved.');
        }

        return $sent;
    }

    private function handleFailure(TelegramException $failure, TelegramPacer $pacer, ?PaceDecision $decision, string $key): void
    {
        if ($failure->configurationMissing) {
            throw new SendDeferred(300);
        }

        if ($failure instanceof ChatUnreachable || $failure instanceof BadRequest) {
            if ($decision !== null) {
                $pacer->succeeded($decision);
            }

            if ($failure instanceof ChatUnreachable) {
                Cache::forget($key);
                throw $failure;
            }

            return;
        }

        $code = $failure->errorCode;
        $retry = $failure instanceof TooManyRequests ? $failure->retryAfter() : null;
        $pacer->recordFailure($retry, $decision);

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
