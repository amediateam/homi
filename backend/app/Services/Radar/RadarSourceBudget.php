<?php

namespace App\Services\Radar;

use App\Enums\SourceDriver;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The source calls one user's radars may cause in a minute beside the starter (WP-45, "Before WP-57 switches radars
 * on"): one bucket of `radar.source_calls_per_minute` that the previews (`RadarPreviews`: a round of feed, count and
 * flow per filter set not in the cache) and the relax options (`RadarRelaxOptions::offer()`: a flow and the missing
 * counts) spend together, for the API and the bot alike. A call the stub answers costs nothing.
 *
 * `take()` counts first and compares then, in one atomic increment, so two requests at once never spend the same
 * calls. A refused take stays counted: the rest of the minute is then closed for smaller ones too, and nothing is ever
 * given back after the window has turned. The caller answers a refusal as it answers a source that is down.
 *
 * The key is that of a named limiter (`md5(<name> . 'user:<id>')`), and `ErasureService` clears it with the user.
 */
final class RadarSourceBudget
{
    public const string LIMITER = 'radar-source-calls';

    private const int DECAY_SECONDS = 60;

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

        return ! RateLimiter::tooManyAttempts($key, $limit)
            && RateLimiter::increment($key, self::DECAY_SECONDS, $calls) <= $limit;
    }

    /** What one call to the driver costs: nothing for the stub, else 1. */
    public static function cost(SourceDriver $driver): int
    {
        return $driver === SourceDriver::Stub ? 0 : 1;
    }
}
