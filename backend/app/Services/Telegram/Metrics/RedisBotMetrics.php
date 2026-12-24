<?php

namespace App\Services\Telegram\Metrics;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * The bot metrics in Redis (WP-50, KV-INF-011): one hash per metric on the default connection, key
 * `<redis prefix>ops:metrics:<metric>`, field `MetricLabels::field()`; counters and histograms with
 * `HINCRBY`, gauges with `HSET`.
 *
 * A Redis error is logged by its class and swallowed: a metric is never worth a failed webhook answer or a lost
 * update. A label that is not allowed still throws (`MetricLabels`), before Redis is asked.
 */
final class RedisBotMetrics implements BotMetrics
{
    public function increment(string $name, array $labels = [], int $by = 1): void
    {
        $key = MetricLabels::key($name);
        $field = MetricLabels::field($labels);

        $this->quietly(fn () => Redis::connection()->hincrby($key, $field, $by));
    }

    public function gauge(string $name, int|float $value, array $labels = []): void
    {
        $key = MetricLabels::key($name);
        $field = MetricLabels::field($labels);

        $this->quietly(fn () => Redis::connection()->hset($key, $field, (string) $value));
    }

    public function observe(string $name, float $seconds, array $labels = []): void
    {
        $key = MetricLabels::key($name);
        $field = MetricLabels::field($labels);
        $bucket = MetricLabels::bucket($field, MetricCatalogue::boundOf($name, $seconds));

        $this->quietly(function () use ($key, $field, $bucket, $seconds): void {
            Redis::connection()->hincrby($key, $bucket, 1);
            Redis::connection()->hincrby($key, MetricLabels::sum($field), MetricLabels::milliseconds($seconds));
        });
    }

    public function read(string $name): array
    {
        $key = MetricLabels::key($name);
        $raw = $this->quietly(fn () => Redis::connection()->hgetall($key));
        $values = [];

        foreach (is_array($raw) ? $raw : [] as $field => $value) {
            if (is_numeric($value)) {
                $values[(string) $field] = preg_match('/^-?\d+$/D', (string) $value) === 1 ? (int) $value : (float) $value;
            }
        }

        ksort($values);

        return $values;
    }

    private function quietly(callable $write): mixed
    {
        try {
            return $write();
        } catch (Throwable $e) {
            Log::warning('telegram.metrics.unavailable', ['exception_class' => $e::class]);

            return null;
        }
    }
}
