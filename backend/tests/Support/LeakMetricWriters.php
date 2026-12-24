<?php

namespace Tests\Support;

use App\Enums\Telegram\TelegramBotKey;
use App\Services\Telegram\Metrics\MetricLabels;
use Symfony\Component\Finder\Finder;

/**
 * The metrics the code writes, read from its source (WP-70): every `->increment(`, `->gauge(` and `->observe(` of a file
 * of `app/` or `routes/` that names `BotMetrics`, but the drivers themselves. `->` leaves out the static calls of `Cache`
 * and `RateLimiter`; a query's `->increment('column')` in such a file would be reported as a metric without a line, so it
 * is seen and not skipped.
 */
final class LeakMetricWriters
{
    /**
     * The stored names with the type of their call, and the calls whose name the source does not show.
     *
     * @return array{written: array<string, list<string>>, unread: list<string>}
     */
    public static function scan(): array
    {
        $written = [];
        $unread = [];

        foreach (Finder::create()->files()->in([app_path(), base_path('routes')])->notPath('Services/Telegram/Metrics')->name('*.php') as $file) {
            $source = $file->getContents();

            if (! str_contains($source, 'BotMetrics')) {
                continue;
            }

            preg_match_all('/->(increment|gauge|observe)\(\s*(?:(\$\w+)|(MetricLabels::forBot\([^\']*)?\'([^\']+)\')?/', $source, $calls, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

            foreach ($calls as [, $call, $variable, $perBot, $name]) {
                if ($variable !== null && preg_match('/'.preg_quote($variable, '/').'\s*=\s*(MetricLabels::forBot\([^\']*)?\'([^\']+)\'/', $source, $assigned, PREG_UNMATCHED_AS_NULL) === 1) {
                    [, $perBot, $name] = $assigned;
                }

                if ($name === null) {
                    $unread[] = $file->getRelativePathname().': '.$call;

                    continue;
                }

                foreach ($perBot === null ? [$name] : array_map(fn (TelegramBotKey $bot): string => MetricLabels::forBot($bot, $name), TelegramBotKey::cases()) as $stored) {
                    $written[$stored][] = ['increment' => 'counter', 'gauge' => 'gauge', 'observe' => 'histogram'][$call];
                }
            }
        }

        return ['written' => array_map(fn (array $types): array => array_values(array_unique($types)), $written), 'unread' => $unread];
    }
}
