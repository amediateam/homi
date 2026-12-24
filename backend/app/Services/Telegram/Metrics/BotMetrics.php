<?php

namespace App\Services\Telegram\Metrics;

use InvalidArgumentException;

/**
 * The counters, gauges and histograms of the application (WP-50, KV-TG-059, KV-INF-011; histograms since WP-70): one
 * hash per metric, one field per label set (a histogram: one field per bucket and one for the sum, `MetricLabels`),
 * published by `GET /api/internal/metrics`. Chosen by `telegram.metrics.driver`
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
     * Counts one duration in the histogram of the label set. The bounds of its buckets are those of `MetricCatalogue`.
     *
     * @param  array<string, string>  $labels
     *
     * @throws InvalidArgumentException when a label name or value is not allowed, or the metric is no histogram
     */
    public function observe(string $name, float $seconds, array $labels = []): void;

    /**
     * Every field of the metric with its value: `_` without labels, else the sorted `label=value` pairs joined by
     * commas; of a histogram, that followed by the bucket or the sum (`MetricLabels::bucket()`, `MetricLabels::sum()`).
     * Empty when nothing was recorded or the storage cannot be read.
     *
     * @return array<string, int|float>
     */
    public function read(string $name): array;
}
