<?php

namespace App\Services\Telegram;

use App\Jobs\Telegram\RefreshWelcomeCounters;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * The welcome's live numbers (WP-52, "Welcome counters"): `/start` never calls the listing source. `get()` reads
 * `bot:welcome:counts`; when the value is older than `bot.welcome.counters_ttl` (or missing) it dispatches the unique
 * `RefreshWelcomeCounters` and answers the stored value meanwhile — while it is younger than
 * `bot.welcome.counters_keep`, else null (the welcome is then sent without its counters line). After a failed refresh
 * nothing is dispatched for `legacy.cache.after_failure` seconds (`failed()`), so a source that is down costs one run
 * and one warning per window, not one per `/start`.
 */
final class WelcomeCounters
{
    public const string KEY = 'bot:welcome:counts';

    /** Set by a failed refresh for `legacy.cache.after_failure` seconds; no refresh is dispatched while it exists. */
    public const string COOLDOWN_KEY = 'bot:welcome:refresh_failed';

    public function get(): ?WelcomeCounts
    {
        $counts = WelcomeCounts::fromArray(Cache::get(self::KEY));
        $age = $counts === null ? null : (int) $counts->at->diffInSeconds(now(), true);

        if (($age === null || $age > Config::integer('bot.welcome.counters_ttl', 600)) && ! Cache::has(self::COOLDOWN_KEY)) {
            RefreshWelcomeCounters::dispatch();
        }

        return $age !== null && $age <= Config::integer('bot.welcome.counters_keep', 86400) ? $counts : null;
    }

    public function put(WelcomeCounts $counts): void
    {
        Cache::forever(self::KEY, $counts->toArray());
    }

    /**
     * A refresh failed: no refresh is dispatched for `legacy.cache.after_failure` seconds (60 when unset), and the
     * warning is logged once per such window.
     */
    public function failed(): void
    {
        $after = config('legacy.cache.after_failure');
        $seconds = is_int($after) && $after > 0 ? $after : 60;
        Cache::put(self::COOLDOWN_KEY, true, $seconds);

        if (Cache::add('bot:welcome:counters_unavailable_logged', true, $seconds)) {
            Log::warning('bot.welcome.counters_unavailable');
        }
    }
}
