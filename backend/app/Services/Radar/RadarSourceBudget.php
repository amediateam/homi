<?php

namespace App\Services\Radar;

use App\Enums\SourceDriver;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The source calls one user's radars may cause in a minute beside the starter (WP-45, "Before WP-57 switches radars
 * on"): one bucket of `radar.source_calls_per_minute` that the previews (`RadarPreviews`: a round of feed, count and
 * flow per filter set not in the cache) and the relax options (`RadarRelaxOptions::offer()`: a flow and the missing
 * counts) spend together, for the API and the bot alike. A call the stub answers costs nothing.
 *
 * `take()` counts first and compares then, one request of a user at a time: `RateLimiter::increment()` alone writes the
 * first amount again after another process created the counter, and loses what was counted in between. A request that
 * waits too long for its turn is refused. A refused take stays counted: the rest of the minute is then closed for
 * smaller ones too, and nothing is ever given back after the window has turned. The caller answers a refusal as it
 * answers a source that is down.
 *
 * The key is that of a named limiter (`md5(<name> . 'user:<id>')`), and `ErasureService` clears it with the user.
 */
final class RadarSourceBudget
{
    public const string LIMITER = 'radar-source-calls';

    private const int DECAY_SECONDS = 60;

    /** How long a crashed request can hold the user's turn, and how long the next one waits for it. */
    private const int LOCK_SECONDS = 5;

    private const int LOCK_WAIT_SECONDS = 3;

    /** The bucket of the user. */
    public static function key(int $userId): string
    {
        return md5(self::LIMITER.'user:'.$userId);
    }

    /** Spends `$calls` source calls of the user's minute; false when they do not fit into what is left of it. */
    public static function take(int $userId, int $calls): bool
    {
        if ($calls <= 0) {
            return true;
        }

        $key = self::key($userId);
        $limit = Config::integer('radar.source_calls_per_minute');

        try {
            return Cache::lock("{$key}:lock", self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, static fn (): bool => ! RateLimiter::tooManyAttempts($key, $limit)
                && RateLimiter::increment($key, self::DECAY_SECONDS, $calls) <= $limit);
        } catch (LockTimeoutException) {
            return false;
        }
    }

    /** What one call to the driver costs: nothing for the stub, else 1. */
    public static function cost(SourceDriver $driver): int
    {
        return $driver === SourceDriver::Stub ? 0 : 1;
    }
}
