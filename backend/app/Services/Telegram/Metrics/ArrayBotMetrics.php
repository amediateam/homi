<?php

namespace App\Services\Telegram\Metrics;

/**
 * The bot metrics in memory (WP-50): the driver of `testing`, bound as a singleton so a test reads what the code
 * under test recorded. The same keys and fields as `RedisBotMetrics`.
 */
final class ArrayBotMetrics implements BotMetrics
{
    /** @var array<string, array<string, int|float>> the hashes by key */
    private array $hashes = [];

    public function increment(string $name, array $labels = [], int $by = 1): void
    {
        $key = MetricLabels::key($name);
        $field = MetricLabels::field($labels);
        $current = $this->hashes[$key][$field] ?? 0;

        $this->hashes[$key][$field] = (int) $current + $by;
    }

    public function gauge(string $name, int|float $value, array $labels = []): void
    {
        $this->hashes[MetricLabels::key($name)][MetricLabels::field($labels)] = $value;
    }

    public function observe(string $name, float $seconds, array $labels = []): void
    {
        $key = MetricLabels::key($name);
        $field = MetricLabels::field($labels);

        foreach ([MetricLabels::bucket($field, MetricCatalogue::boundOf($name, $seconds)) => 1, MetricLabels::sum($field) => MetricLabels::milliseconds($seconds)] as $part => $by) {
            $this->hashes[$key][$part] = (int) ($this->hashes[$key][$part] ?? 0) + $by;
        }
    }

    public function read(string $name): array
    {
        $values = $this->hashes[MetricLabels::key($name)] ?? [];
        ksort($values);

        return $values;
    }

    /**
     * Every hash recorded, by key (for the tests that scan all fields).
     *
     * @return array<string, array<string, int|float>>
     */
    public function all(): array
    {
        return $this->hashes;
    }
}
