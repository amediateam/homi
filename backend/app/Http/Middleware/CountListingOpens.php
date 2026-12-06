<?php

namespace App\Http\Middleware;

use App\Exceptions\Listings\DailyLimitReached;
use App\Models\User;
use App\Services\Listings\ListingOpens;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The daily cap on opening full listing cards (WP-40, DEC-59, alias `listing-opens`, on `GET /listings/{number}` beside
 * `throttle:v1-listing`): one user opens at most `rate_limits.listing_opens_per_day` different full cards in 24 hours
 * (DEC-104, DEC-107); the next one answers `429 rate_limited` with `reason: "daily"` and `Retry-After`, the seconds
 * until the count starts again (`DailyLimitReached`).
 *
 * - The preview (`preview=1`) is not counted and never refused here (DEC-105).
 * - A card this user opened inside the 24 hours opens again for free, also after the cap (favourites, Back, «Повторить»):
 *   each counted card leaves a marker for 24 hours.
 * - Only an answered card counts: the counter moves after a `200`, so a `404`, a refusal or an error costs nothing.
 * - Counted per user, never per address; an actor that is not a `User` passes.
 *
 * The count is a window that starts at the first counted card and lasts 24 hours (the legacy texts say "in the past
 * 24 hours", not the calendar day). The counter and the markers are `ListingOpens`', shared with the bot's card opens
 * (DEC-126). Sorted after the access gate and the route's checks, before the stub answer
 * (`bootstrap/app.php`).
 */
class CountListingOpens
{
    public const int WINDOW_SECONDS = ListingOpens::WINDOW_SECONDS;

    public function __construct(private ListingOpens $opens) {}

    /**
     * @param  Closure(Request): Response  $next
     *
     * @throws DailyLimitReached
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $number = $request->route('number');

        if (! $user instanceof User || ! is_string($number) || $request->boolean('preview')) {
            return $next($request);
        }

        $retryAfter = $this->opens->refusal($user, (int) $number);

        if ($retryAfter !== null) {
            throw new DailyLimitReached($retryAfter);
        }

        $response = $next($request);

        if ($response->getStatusCode() === Response::HTTP_OK) {
            $this->opens->count($user, (int) $number);
        }

        return $response;
    }

    /** `ListingOpens::exhaustUntil()` (DEC-117). */
    public static function exhaustUntil(User $user, CarbonImmutable $until): void
    {
        app(ListingOpens::class)->exhaustUntil($user, $until);
    }
}
