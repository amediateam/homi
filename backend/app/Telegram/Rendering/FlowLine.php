<?php

namespace App\Telegram\Rendering;

use InvalidArgumentException;

/**
 * The flow line of the review (WP-54, TXT-BOT-028, BR-BOT-040): how many listings of the draft appeared in the last
 * week. None → «не было»; 1 … 6 → `N объявления за неделю`; 7 and more → `≈round(week / 7) объявления в день`. The
 * plural forms are the catalogue's. DEV-021 (`bot.dev021`, off) would replace it by the shared flow formatter.
 */
final class FlowLine
{
    public static function for(int $week, string $locale): string
    {
        if ($week < 0) {
            throw new InvalidArgumentException('A week of listings is never negative.');
        }

        return match (true) {
            $week === 0 => BotText::get('review.flow.none', [], $locale),
            $week < 7 => BotText::choice('review.flow.per_week', $week, [], $locale),
            default => BotText::choice('review.flow.per_day', (int) round($week / 7), [], $locale),
        };
    }
}
