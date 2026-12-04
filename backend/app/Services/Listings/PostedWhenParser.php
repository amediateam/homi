<?php

namespace App\Services\Listings;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;

/**
 * The posting time of a listing for the mixed feed's `new` order only (WP-86, "Cross-source order"): legacy's
 * `posted_at`, else its age label `posted.when`. The client still shows the age itself (WP-12, "Listing preview").
 *
 * `when` is read in the forms of the stub catalogue and of legacy's Russian fixtures — «сегодня», «вчера», «на днях»,
 * «N день/дня/дней назад», «N ч/час/часа/часов назад», «N мин/минут назад» — and in HOMI's own uz and en forms of
 * `lang/*\/listings.php` («bugun», «kecha», «yaqinda», «N kun oldin», «N soat oldin», «N daqiqa oldin»; «today»,
 * «yesterday», «recently», «N days ago», «N hours ago», «N minutes ago»), whatever the request's locale; anything else is
 * `null`. Each form gives the latest moment it allows in Asia/Tashkent, at hour precision: «сегодня» and a number of
 * minutes now, a number of hours now less those hours, «вчера» the start of today, «N дней назад» the start of the
 * day N − 1 days ago, «на днях» the start of yesterday — so an item without its time keeps its place among newer ones
 * rather than dropping behind them.
 */
final class PostedWhenParser
{
    public const string TIMEZONE = 'Asia/Tashkent';

    /** @var list<string> */
    private const array TODAY = ['сегодня', 'bugun', 'today', 'только что', 'just now'];

    /** @var list<string> */
    private const array YESTERDAY = ['вчера', 'kecha', 'yesterday'];

    /** @var list<string> */
    private const array RECENTLY = ['на днях', 'yaqinda', 'recently'];

    private const string DAYS = '/^(\d{1,4})\s*(?:день|дня|дней|дн\.?|kun|days?)\s+(?:назад|oldin|ago)$/u';

    private const string HOURS = '/^(\d{1,4})\s*(?:ч\.?|час|часа|часов|soat|hours?|h)\s+(?:назад|oldin|ago)$/u';

    private const string MINUTES = '/^(\d{1,4})\s*(?:мин\.?|минуту|минуты|минут|daqiqa|minutes?|min)\s+(?:назад|oldin|ago)$/u';

    /** The latest moment `when` allows, in UTC; `null` for a form it does not know. */
    public static function parse(string $when, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        $now = ($now ?? CarbonImmutable::now())->setTimezone(self::TIMEZONE);
        $text = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $when)));
        $today = $now->startOfDay();

        $at = match (true) {
            in_array($text, self::TODAY, true) => $now,
            in_array($text, self::YESTERDAY, true) => $today,
            in_array($text, self::RECENTLY, true) => $today->subDay(),
            preg_match(self::DAYS, $text, $m) === 1 => (int) $m[1] === 0 ? $now : $today->subDays((int) $m[1] - 1),
            preg_match(self::HOURS, $text, $m) === 1 => $now->subHours((int) $m[1]),
            preg_match(self::MINUTES, $text, $m) === 1 => $now,
            default => null,
        };

        return $at?->utc();
    }

    /** An ISO 8601 time, in UTC; one without a zone is read in Asia/Tashkent (Q-API-083); `null` when unreadable. */
    public static function at(string $at): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(?<zone>Z|[+-]\d{2}:?\d{2})?$/D', trim($at), $m) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim($at), isset($m['zone']) ? null : self::TIMEZONE)->utc();
        } catch (InvalidFormatException) {
            return null;
        }
    }
}
