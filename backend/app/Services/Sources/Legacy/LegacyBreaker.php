<?php

namespace App\Services\Sources\Legacy;

use App\Exceptions\Sources\SourceUnavailable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * The circuit breaker of the legacy client (`25` §4.5): when legacy keeps failing, calls answer `source_unavailable`
 * at once instead of waiting 15 s each.
 *
 * `legacy.breaker.failures` consecutive failures within `window` seconds of the first of them open it for
 * `open_for` seconds; a `429` opens it for its `Retry-After`, at most `open_max`. Once that time has passed, one
 * caller, chosen by a cache lock, sends a probe while every other caller still fails at once; the probe's success
 * closes the breaker, its failure opens it again; only the probe closes it, so a call that was already under way when
 * it opened cannot. What counts as a failure is the client's decision: an answered call that is not one (a `2xx`, a
 * `404`, a contract error, a pause, the daily limit) resets the count. State changes are
 * logged at `warning`. The state lives in the cache, so every PHP process shares it.
 *
 * An optional call (`LegacyCall::$optional`, the translation of WP-43) asks `admitOptional()` instead: it is refused
 * while the breaker is open or waiting for its probe, never becomes the probe, and its outcome is never reported
 * here, so a slow translator cannot open the breaker that every listing read shares.
 */
final class LegacyBreaker
{
    /** How long the state of an opened breaker is kept after it may be probed, so the probe can still find it. */
    private const int KEEP_SECONDS = 86_400;

    public function __construct(
        private readonly Repository $cache,
        private readonly string $prefix = 'legacy:breaker',
    ) {}

    /**
     * Lets a call through, or refuses it while the breaker is open. Returns the probe lock when this call is the
     * probe of a breaker that may close; the caller passes it back to `succeeded()` or `failed()`.
     *
     * @throws SourceUnavailable
     */
    public function admit(): ?Lock
    {
        // Redis gives a stored number back as a numeric string, the array store as an int.
        $openUntil = $this->cache->get("{$this->prefix}:open_until");

        if (! is_numeric($openUntil)) {
            return null;
        }

        if (now()->getTimestamp() < (int) $openUntil) {
            throw new SourceUnavailable;
        }

        $lock = $this->lockProvider()->lock("{$this->prefix}:probe", self::probeSeconds());

        if (! $lock->get()) {
            throw new SourceUnavailable;
        }

        return $lock;
    }

    /**
     * Lets an optional call through only while the breaker is closed: an open one, or one whose time is up but whose
     * probe has not closed it yet, refuses it. It never takes the probe, so only a regular call closes the breaker.
     *
     * @throws SourceUnavailable
     */
    public function admitOptional(): void
    {
        if (is_numeric($this->cache->get("{$this->prefix}:open_until"))) {
            throw new SourceUnavailable;
        }
    }

    /**
     * Whether the breaker refuses every regular call now: opened, and its time not up yet. Only reads the state — it
     * admits no call, takes no probe lock and writes nothing — for a caller that skips its work while legacy is down
     * (WP-46: `radar:poll`). Once the time is up it answers false although no probe has closed the breaker yet, so such
     * a caller goes on and one of its calls can become the probe; otherwise a breaker whose only traffic is background
     * work would never close.
     *
     * @phpstan-impure
     */
    public function isOpen(): bool
    {
        $openUntil = $this->cache->get("{$this->prefix}:open_until");

        return is_numeric($openUntil) && now()->getTimestamp() < (int) $openUntil;
    }

    /**
     * When the breaker opened (a Unix time), `null` while it is closed (WP-70, the metrics endpoint). Other than
     * `isOpen()` it counts from the first opening until a probe has closed the breaker, so an outage that outlasts
     * `open_for` many times is one opening. Only reads the state.
     */
    public function openedAt(): ?int
    {
        if (! is_numeric($this->cache->get("{$this->prefix}:open_until"))) {
            return null;
        }

        $openedAt = $this->cache->get("{$this->prefix}:opened_at");

        return is_numeric($openedAt) ? (int) $openedAt : now()->getTimestamp();
    }

    /** An answered call that is not a failure: the count starts again, and the probe's success closes the breaker. */
    public function succeeded(?Lock $probe): void
    {
        $this->cache->forget("{$this->prefix}:failures");

        if ($probe === null) {
            return;
        }

        $this->cache->forget("{$this->prefix}:open_until");
        $this->cache->forget("{$this->prefix}:opened_at");
        Log::warning('The legacy breaker closed.', ['breaker' => $this->prefix]);
        $probe->release();
    }

    /** A failure: counted, and the breaker opens at the threshold or when the probe failed. */
    public function failed(?Lock $probe): void
    {
        if ($probe !== null) {
            $this->open(Config::integer('legacy.breaker.open_for'), 'the probe failed');
            $probe->release();

            return;
        }

        $this->cache->add("{$this->prefix}:failures", 0, Config::integer('legacy.breaker.window'));
        $failures = (int) $this->cache->increment("{$this->prefix}:failures");

        if ($failures >= Config::integer('legacy.breaker.failures')) {
            $this->open(Config::integer('legacy.breaker.open_for'), "{$failures} failures in a row");
        }
    }

    /** Legacy asked HOMI to slow down (`429`): open for `Retry-After` seconds, at most `open_max`. */
    public function throttled(int $retryAfter, ?Lock $probe): void
    {
        $this->open(max(1, min($retryAfter, Config::integer('legacy.breaker.open_max'))), 'legacy answered 429');
        $probe?->release();
    }

    /** How long a probe may take: every attempt with its timeouts, the pause between them and the limiter's waits. */
    private static function probeSeconds(): int
    {
        $attempts = 1 + max(0, Config::integer('legacy.retry.times'));
        $waits = Config::integer('legacy.retry.sleep_ms') + $attempts * Config::integer('legacy.rate.max_wait_ms');

        return $attempts * (Config::integer('legacy.timeout') + Config::integer('legacy.connect_timeout')) + (int) ceil($waits / 1000) + 5;
    }

    private function open(int $seconds, string $why): void
    {
        $openedAt = $this->openedAt() ?? now()->getTimestamp();
        $this->cache->forget("{$this->prefix}:failures");
        $this->cache->put("{$this->prefix}:opened_at", $openedAt, $seconds + self::KEEP_SECONDS);
        $this->cache->put("{$this->prefix}:open_until", now()->getTimestamp() + $seconds, $seconds + self::KEEP_SECONDS);
        Log::warning('The legacy breaker opened.', ['seconds' => $seconds, 'why' => $why, 'breaker' => $this->prefix]);
    }

    private function lockProvider(): LockProvider
    {
        $store = $this->cache->getStore();

        return $store instanceof LockProvider ? $store : throw new LogicException('The cache store of the legacy breaker cannot lock.');
    }
}
