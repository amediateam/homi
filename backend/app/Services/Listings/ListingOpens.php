<?php

namespace App\Services\Listings;

use App\Models\User;
use App\Services\Access\RateLimits;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The daily cap on opening full listing cards (DEC-59, DEC-104, DEC-107; DEC-126 for the bot): a user opens at most
 * `rate_limits.listing_opens_per_day` different full cards in 24 hours, in the Mini App (`CountListingOpens`) and by a
 * press in the bot (`OpenListingByNumber`) together. One counter per user, `listing-opens:user:<id>`, a window that
 * starts at the first counted card and lasts 24 hours; each counted card leaves a marker
 * `listing-opens:user:<id>:<number>` for the window, so a card opened again inside it — in either place, also past the
 * cap — is free and never counted twice.
 */
final class ListingOpens
{
    public const int WINDOW_SECONDS = 86_400;

    /** Whether the user opened the card inside the window: it opens again for free. */
    public function opened(User $user, int $number): bool
    {
        return Cache::has(self::marker($user, $number));
    }

    /** The seconds until the count starts again when opening the card now is refused, null when it is allowed. */
    public function refusal(User $user, int $number): ?int
    {
        if ($this->opened($user, $number)) {
            return null;
        }

        $counter = self::counter($user);

        return RateLimiter::tooManyAttempts($counter, RateLimits::value('listing_opens_per_day'))
            ? max(1, RateLimiter::availableIn($counter))
            : null;
    }

    /** Counts an answered card: once per listing inside the window. */
    public function count(User $user, int $number): void
    {
        if (Cache::add(self::marker($user, $number), true, self::WINDOW_SECONDS)) {
            RateLimiter::hit(self::counter($user), self::WINDOW_SECONDS);
        }
    }

    /**
     * Counts the user's card opens as used up until the moment (DEC-117: a subject that erased its data and came back
     * the same Asia/Tashkent day): the counter is raised to the cap with a window that ends then.
     */
    public function exhaustUntil(User $user, CarbonImmutable $until): void
    {
        $counter = self::counter($user);
        $left = RateLimits::value('listing_opens_per_day') - RateLimiter::attempts($counter);

        if ($left > 0) {
            RateLimiter::increment($counter, max(1, $until->getTimestamp() - CarbonImmutable::now()->getTimestamp()), $left);
        }
    }

    public static function counter(User $user): string
    {
        return 'listing-opens:user:'.$user->id;
    }

    public static function marker(User $user, int $number): string
    {
        return 'listing-opens:user:'.$user->id.':'.$number;
    }
}
