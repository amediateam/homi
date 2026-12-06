<?php

namespace App\Services\Personal;

use App\Models\User;
use App\Services\Access\RateLimits;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The daily cap on reports (DEC-127): one count per user for the Mini App's `POST /listings/{number}/reports` and the
 * bot's `Уже сдано` (`rt:1`) and `Это риелтор` (`ag:1`) together. The bucket is the one the `v1-reports` route limiter
 * fills (`AppServiceProvider::configureRateLimiting()`: `Limit::perDay(rate_limits.reports.per_day)->by('user:<id>')`,
 * which `ThrottleRequests` stores as `md5('v1-reports' . 'user:<id>')`), so either side's report counts against both;
 * `ErasureService` clears the same bucket. A withdrawal is never counted.
 */
final readonly class ReportQuota
{
    /** The route limiter whose bucket is shared. */
    public const string LIMITER = 'v1-reports';

    /** `Limit::perDay()`. */
    private const int WINDOW_SECONDS = 86_400;

    /** The bucket of the user, as `ThrottleRequests` names it for the named limiter (keys hashed, its default). */
    public static function bucket(User $user): string
    {
        return md5(self::LIMITER.'user:'.$user->getKey());
    }

    /** Whether the user has used up the day's reports. */
    public function refused(User $user): bool
    {
        return RateLimiter::tooManyAttempts(self::bucket($user), RateLimits::value('reports.per_day'));
    }

    /** Counts one report. */
    public function count(User $user): void
    {
        RateLimiter::hit(self::bucket($user), self::WINDOW_SECONDS);
    }
}
