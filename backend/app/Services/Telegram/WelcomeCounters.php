<?php

namespace App\Services\Telegram;

use App\Jobs\Telegram\RefreshWelcomeCounters;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;

/**
 * The welcome's live numbers (WP-52, "Welcome counters"): `/start` never calls the listing source. `get()` reads
 * `bot:welcome:counts`; when the value is older than `bot.welcome.counters_ttl` (or missing) it dispatches the unique
 * `RefreshWelcomeCounters` and answers the stored value meanwhile — while it is younger than
 * `bot.welcome.counters_keep`, else null (the welcome is then sent without its counters line).
 */
final class WelcomeCounters
{
    public const string KEY = 'bot:welcome:counts';

    public function get(): ?WelcomeCounts
    {
        $counts = WelcomeCounts::fromArray(Cache::get(self::KEY));
        $age = $counts === null ? null : (int) $counts->at->diffInSeconds(now(), true);

        if ($age === null || $age > Config::integer('bot.welcome.counters_ttl', 600)) {
            RefreshWelcomeCounters::dispatch();
        }

        return $age !== null && $age <= Config::integer('bot.welcome.counters_keep', 86400) ? $counts : null;
    }

    public function put(WelcomeCounts $counts): void
    {
        Cache::forever(self::KEY, $counts->toArray());
    }
}
