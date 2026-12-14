<?php

namespace App\Services\Delivery;

use App\Enums\Telegram\TelegramBotKey;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Services\Telegram\Metrics\MetricLabels;
use App\Telegram\Client\TelegramBotIdentity;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final readonly class TelegramPacer
{
    private const int SECOND_MS = 1000;

    private const int FAILURE_WINDOW_SECONDS = 60;

    private const int LOCK_SECONDS = 5;

    private const int PROBE_SECONDS = 60;

    public function __construct(
        private TelegramBotIdentity $bot,
        private DeliveryPause $pause,
        private BotMetrics $metrics,
        private RateLimiter $limiter,
    ) {}

    public function forBot(TelegramBotKey $bot): self
    {
        return new self(TelegramBotIdentity::for($bot), $this->pause, $this->metrics, $this->limiter);
    }

    public function blocked(): ?PaceDecision
    {
        return $this->blockedAt($this->bot->id(), now()->getTimestampMs());
    }

    /**
     * The effective broadcast share per second (WP-57 G14): `min(delivery.broadcast_rate, max(1, global − 15))`, never
     * below 1, so at least 15 slots of the global rate stay with radar cards and digests.
     */
    public static function broadcastRate(): int
    {
        $headroom = max(1, Config::integer('telegram.pacing.global_per_second') - 15);

        return max(1, min(Config::integer('delivery.broadcast_rate'), $headroom));
    }

    /**
     * The claim runs under the pacer lock. It may claim the send record in cache only. It must not make other
     * network calls, access the database, or call the pacer again.
     *
     * @param  (Closure(): void)|null  $claim
     */
    public function reserve(int $userId, bool $followUp = false, bool $broadcast = false, ?Closure $claim = null, bool $feedBreaker = true): PaceDecision
    {
        $botId = $this->bot->id();
        $lock = Cache::lock("tg:pace:lock:{$botId}", self::LOCK_SECONDS);
        $decision = $lock->get(fn (): PaceDecision => $this->reserveLocked($botId, $userId, $followUp, $broadcast, $claim, $feedBreaker));

        if (! $decision instanceof PaceDecision) {
            $decision = PaceDecision::defer(1, 'busy');
        }

        if ($decision->cause !== null) {
            $this->metrics->increment(MetricLabels::forBot($this->bot->key, 'telegram_send_deferred_total'), ['cause' => $decision->cause]);
        }

        return $decision;
    }

    private function blockedAt(int $botId, int $now): ?PaceDecision
    {
        if (! $this->bot->isSupport() && $this->pause->isOn()) {
            return PaceDecision::defer(60, 'paused');
        }

        $until = (int) Cache::get("tg:pause_until:{$botId}", 0);

        if ($until > $now) {
            return PaceDecision::defer(self::secondsUntil($until, $now), 'retry_after');
        }

        $breaker = $this->breaker($botId);
        $until = max($breaker['openUntil'], $breaker['probeUntil']);

        if ($until > $now) {
            return PaceDecision::defer(self::secondsUntil($until, $now), 'breaker');
        }

        return null;
    }

    /**
     * Admit against a rolling second so the wall-clock boundary cannot double the rate.
     *
     * @param  (Closure(): void)|null  $claim
     */
    private function reserveLocked(int $botId, int $userId, bool $followUp, bool $broadcast, ?Closure $claim, bool $feedBreaker): PaceDecision
    {
        $now = now()->getTimestampMs();
        $blocked = $this->blockedAt($botId, $now);

        if ($blocked !== null) {
            return $blocked;
        }

        $breaker = $this->breaker($botId);
        $contended = $this->limiter->attempts("tg:breaker:{$botId}:contended");

        if ($feedBreaker && $breaker['openUntil'] === 0 && $contended > 0) {
            $failures = $contended + count($this->recent("tg:breaker:{$botId}:failures", $now - self::FAILURE_WINDOW_SECONDS * self::SECOND_MS));

            if ($failures >= $this->threshold()) {
                $this->open($botId, $now);
                $this->logOpening($failures);

                return PaceDecision::defer($this->openSeconds(), 'breaker');
            }
        }

        $user = "tg:pace:user:{$botId}:{$userId}";

        $previousUserDeadline = ! $followUp || $claim !== null ? Cache::get($user) : null;

        if (! $followUp && (int) $previousUserDeadline > $now) {
            return PaceDecision::defer(1, 'chat');
        }

        $broadcastKey = "tg:pace:broadcast:{$botId}";
        $broadcastRecent = $broadcast ? $this->recent($broadcastKey, $now - self::SECOND_MS) : [];

        if ($broadcast && count($broadcastRecent) >= self::broadcastRate()) {
            return PaceDecision::defer(1, 'broadcast');
        }

        $global = "tg:pace:global:{$botId}";
        $recent = $this->recent($global, $now - self::SECOND_MS);
        $limit = Config::integer('telegram.pacing.global_per_second');
        $maxDelay = max(1, Config::integer('telegram.pacing.max_release_seconds'));

        if ($limit < 1) {
            return PaceDecision::defer($maxDelay, 'global');
        }

        if (count($recent) >= $limit) {
            $waiting = $this->limiter->hit("tg:pace:waiting:{$botId}", $maxDelay);

            return PaceDecision::defer(min($maxDelay, (int) ceil($waiting / $limit)), 'global');
        }

        $probe = null;

        if ($feedBreaker && $breaker['openUntil'] > 0) {
            $probe = (string) Str::uuid();
            $this->saveBreaker($botId, array_replace($breaker, [
                'probe' => $probe,
                'probeUntil' => $now + self::PROBE_SECONDS * self::SECOND_MS,
            ]));
        }

        if (! Cache::put($global, [...$recent, $now], 2) || ! Cache::put($user, $now + self::SECOND_MS, 2)) {
            return PaceDecision::defer(1, 'busy');
        }

        if ($broadcast && ! Cache::put($broadcastKey, [...$broadcastRecent, $now], 2)) {
            return PaceDecision::defer(1, 'busy');
        }

        if ($claim !== null) {
            try {
                $claim();
            } catch (Throwable $failure) {
                $this->releaseUnsent($global, $recent);
                $this->releaseUnsent($user, $previousUserDeadline);

                if ($broadcast) {
                    $this->releaseUnsent($broadcastKey, $broadcastRecent);
                }

                if ($probe !== null) {
                    $this->saveBreaker($botId, $breaker);
                }

                throw $failure;
            }
        }

        return PaceDecision::allow($probe);
    }

    /** Restore the counter while still holding the same pacer lock. */
    private function releaseUnsent(string $key, mixed $previous): void
    {
        if ($previous === null || $previous === []) {
            Cache::forget($key);
        } else {
            Cache::put($key, $previous, 2);
        }
    }

    public function succeeded(PaceDecision $decision): void
    {
        if ($decision->probe === null) {
            return;
        }

        $botId = $this->bot->id();
        Cache::lock("tg:pace:lock:{$botId}", self::LOCK_SECONDS)->get(function () use ($botId, $decision): void {
            if ($this->breaker($botId)['probe'] === $decision->probe) {
                Cache::forget("tg:breaker:{$botId}");
                Cache::forget("tg:breaker:{$botId}:failures");
                $this->limiter->clear("tg:breaker:{$botId}:contended");
            }
        });
    }

    public function recordFailure(?int $retryAfter = null, ?PaceDecision $decision = null): void
    {
        $botId = $this->bot->id();
        $lock = Cache::lock("tg:pace:lock:{$botId}", self::LOCK_SECONDS);
        $opened = $lock->get(fn (): int => $this->failureLocked($botId, $retryAfter, $decision));

        if ($opened === false) {
            $this->extendPause($botId, $retryAfter, now()->getTimestampMs());
            $this->limiter->hit("tg:breaker:{$botId}:contended", self::FAILURE_WINDOW_SECONDS);
        }

        if (is_int($opened) && $opened > 0) {
            $this->logOpening($opened);
        }
    }

    /** Extends the bot's flood-wait pause without updating its circuit breaker. */
    public function recordFloodWait(int $retryAfter): void
    {
        $botId = $this->bot->id();
        $lock = Cache::lock("tg:pace:lock:{$botId}", self::LOCK_SECONDS);
        $extend = function () use ($botId, $retryAfter): void {
            $this->extendPause($botId, $retryAfter, now()->getTimestampMs());
        };

        if ($lock->get($extend) === false) {
            $extend();
        }
    }

    private function failureLocked(int $botId, ?int $retryAfter, ?PaceDecision $decision): int
    {
        $now = now()->getTimestampMs();
        $this->extendPause($botId, $retryAfter, $now);

        $breaker = $this->breaker($botId);
        $probeFailed = $decision?->probe !== null && $breaker['probe'] === $decision->probe;

        if ($breaker['openUntil'] > $now || ($breaker['openUntil'] > 0 && ! $probeFailed)) {
            return 0;
        }

        $failureKey = "tg:breaker:{$botId}:failures";
        $failures = [...$this->recent($failureKey, $now - self::FAILURE_WINDOW_SECONDS * self::SECOND_MS), $now];
        Cache::put($failureKey, $failures, self::FAILURE_WINDOW_SECONDS + 1);
        $count = count($failures) + $this->limiter->attempts("tg:breaker:{$botId}:contended");

        if (! $probeFailed && $count < $this->threshold()) {
            return 0;
        }

        $this->open($botId, $now);

        return $count;
    }

    private function extendPause(int $botId, ?int $retryAfter, int $now): void
    {
        if ($retryAfter === null) {
            return;
        }

        $key = "tg:pause_until:{$botId}";
        $until = $now + $retryAfter * self::SECOND_MS;

        if ($until > (int) Cache::get($key, 0)) {
            Cache::put($key, $until, $retryAfter + 1);
        }
    }

    private function open(int $botId, int $now): void
    {
        $this->saveBreaker($botId, [
            'openUntil' => $now + $this->openSeconds() * self::SECOND_MS,
            'probeUntil' => 0,
            'probe' => null,
        ]);
    }

    private function logOpening(int $count): void
    {
        $context = ['reason' => 'failure_threshold', 'count' => $count];

        if ($this->bot->isSupport()) {
            $context['bot'] = $this->bot->key->value;
        }

        Log::warning('telegram.breaker.open', $context);
        $this->metrics->increment(MetricLabels::forBot($this->bot->key, 'telegram_breaker_open_total'));
    }

    private function threshold(): int
    {
        return max(1, Config::integer('telegram.pacing.breaker_threshold'));
    }

    /** @return array{openUntil: int, probeUntil: int, probe: string|null} */
    private function breaker(int $botId): array
    {
        return Cache::get("tg:breaker:{$botId}", ['openUntil' => 0, 'probeUntil' => 0, 'probe' => null]);
    }

    /** @param array{openUntil: int, probeUntil: int, probe: string|null} $breaker */
    private function saveBreaker(int $botId, array $breaker): void
    {
        Cache::put("tg:breaker:{$botId}", $breaker, $this->openSeconds() + self::PROBE_SECONDS + 1);
    }

    /** @return list<int> */
    private function recent(string $key, int $after): array
    {
        /** @var list<int> $timestamps */
        $timestamps = Cache::get($key, []);

        return array_values(array_filter($timestamps, static fn (int $time): bool => $time > $after));
    }

    private function openSeconds(): int
    {
        return max(1, Config::integer('telegram.pacing.breaker_open_seconds'));
    }

    private static function secondsUntil(int $until, int $now): int
    {
        return (int) ceil(($until - $now) / self::SECOND_MS);
    }
}
