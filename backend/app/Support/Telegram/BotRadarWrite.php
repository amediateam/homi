<?php

namespace App\Support\Telegram;

use Closure;

/**
 * The scope of a radar write the bot makes itself (WP-54, "Save, starter list, tip"): a handler of the bot calls
 * `RadarService` inside `run()`, and `QueueStarterListOnRadarSaved` dispatches no starter list for a `RadarSaved` raised
 * within it, because the handler sends its own list — after the sticker, with the tip. `RadarSaved` is raised after the
 * commit, which for the bot (no transaction around its handlers) is still inside `create()`, so inside the scope.
 */
final class BotRadarWrite
{
    private static int $depth = 0;

    /**
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public static function run(Closure $write): mixed
    {
        self::$depth++;

        try {
            return $write();
        } finally {
            self::$depth--;
        }
    }

    public static function active(): bool
    {
        return self::$depth > 0;
    }
}
