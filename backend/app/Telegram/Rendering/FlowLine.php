<?php

namespace App\Telegram\Rendering;

use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * The flow line of the review (WP-54, TXT-BOT-028, BR-BOT-040): how many listings of the draft appeared in the last
 * week. None → «не было»; 1 … 6 → `N объявления за неделю`; 7 and more → `≈round(week / 7) объявления в день`. The
 * plural forms are the catalogue's.
 *
 * DEV-021 (`bot.dev021`, off; its tests `todo` until it is approved): one flow vocabulary with the Mini App — the rule
 * of its shared formatter (`flowRate` of `@homi/i18n/format`: none for 0, the weekly count under one a day by the
 * answer's `days`, else the daily count rounded) and the wording of its filters sheet (`review.flow_shared.*`, the
 * `sheet.flow*` texts of the legacy catalogue).
 */
final class FlowLine
{
    public static function for(int $week, string $locale, int $days = 7): string
    {
        if ($week < 0) {
            throw new InvalidArgumentException('A week of listings is never negative.');
        }

        if (Config::boolean('bot.dev021')) {
            return self::shared($week, $days > 0 ? $days : 7, $locale);
        }

        return match (true) {
            $week === 0 => BotText::get('review.flow.none', [], $locale),
            $week < 7 => BotText::choice('review.flow.per_week', $week, [], $locale),
            default => BotText::choice('review.flow.per_day', (int) round($week / 7), [], $locale),
        };
    }

    private static function shared(int $week, int $days, string $locale): string
    {
        return match (true) {
            $week === 0 => BotText::get('review.flow_shared.none', [], $locale),
            $week / $days < 1 => BotText::get('review.flow_shared.per_week', ['n' => (string) $week], $locale),
            default => BotText::get('review.flow_shared.per_day', ['n' => (string) (int) round($week / $days)], $locale),
        };
    }
}
