<?php

namespace App\Services\Radar;

use App\Models\User;
use App\Services\Access\RateLimits;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The per-user limit of radar writes (SEC-REQ-027), one bucket for the API and the bot (WP-55): the API's routes count
 * it through the named limiter `v1-radars` (`AppServiceProvider`, `rate_limits.radars.per_minute`, 30 a minute) and
 * the bot through `attempt()`, on the same key `ThrottleRequests` builds for a named limiter — `md5('v1-radars' .
 * 'user:<id>')`. WP-47's erasure clears it with the other buckets of `ErasureService::USER_LIMITERS`.
 *
 * The bot counts its real writes only: pause, resume, the delivery mode, clearing the hidden rules, removing one rule,
 * the delete confirmation and the save of an edit — never a view (the list, the card, the delete question).
 */
final class RadarWriteLimit
{
    public const string LIMITER = 'v1-radars';

    private const int DECAY_SECONDS = 60;

    /** The bucket of the user, the same key as the API's `v1-radars` limiter. */
    public static function key(int $userId): string
    {
        return md5(self::LIMITER.'user:'.$userId);
    }

    /** Counts one radar write of the user; false, and nothing counted, while the minute's writes are used up. */
    public static function attempt(User $user): bool
    {
        $key = self::key((int) $user->getKey());

        if (RateLimiter::tooManyAttempts($key, RateLimits::value('radars.per_minute'))) {
            return false;
        }

        RateLimiter::hit($key, self::DECAY_SECONDS);

        return true;
    }
}
