<?php

namespace App\Services\Telegram\Metrics;

use InvalidArgumentException;

/**
 * The bot's counters and gauges (WP-50, KV-TG-059, KV-INF-011): one hash per metric, one field per label set, so the
 * endpoint or exporter of WP-70 can publish them without a change here. Chosen by `telegram.metrics.driver`
 * (`redis`, `array` under `testing`).
 *
 * Labels never hold a user id, a chat id, a phone or a secret: `MetricLabels::field()` accepts only the label names
 * of `MetricLabels::NAMES` and short values without a run of four digits, and throws on anything else (a programming
 * error, found by the tests). A driver never throws for its storage: a metric that cannot be written is lost, the
 * request or job that counted it goes on.
 */
interface BotMetrics
{
    /**
     * Adds `$by` to the counter of the label set.
     *
     * @param  array<string, string>  $labels
     *
     * @throws InvalidArgumentException when a label name or value is not allowed
     */
    public function increment(string $name, array $labels = [], int $by = 1): void;

    /**
     * Sets the gauge of the label set.
     *
     * @param  array<string, string>  $labels
     *
     * @throws InvalidArgumentException when a label name or value is not allowed
     */
    public function gauge(string $name, int|float $value, array $labels = []): void;

    /**
     * Every field of the metric with its value: `_` without labels, else the sorted `label=value` pairs joined by
     * commas. Empty when nothing was recorded or the storage cannot be read.
     *
     * @return array<string, int|float>
     */
    public function read(string $name): array;
}
