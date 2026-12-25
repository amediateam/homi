<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Services\Delivery\DeliveryPause;
use App\Services\Parsing\LlmGateway;
use App\Services\Sources\Legacy\LegacyBreaker;
use App\Services\Telegram\Metrics\ArrayBotMetrics;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Services\Telegram\Metrics\MetricCatalogue;
use App\Services\Telegram\Metrics\RedisBotMetrics;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * `GET /api/internal/metrics` (WP-70): the metrics of `MetricCatalogue` in the Prometheus text format 0.0.4, for the
 * scraper of the production track.
 *
 * | Request                                                      | Answer                            |
 * | ------------------------------------------------------------ | --------------------------------- |
 * | `GET` with `metrics.token` from an address of `allowed_ips`  | `200`, every metric with a value  |
 * | the same while Redis cannot be read                          | `503`, so the scrape fails        |
 * | anything else: method, token, address, a blank configuration | the `404` of an unknown API route |
 *
 * The route takes every method, so another one is answered `404` here instead of a `405` that would name the route.
 * `BotMetrics::read()` answers an empty list for a Redis error, so Redis is asked itself, before the reads and again
 * after them: a scrape is never empty or cut short under a `200`.
 *
 * Five gauges are not stored but read at the scrape (`live()`): the state of the legacy breaker, the day's spend of the
 * language model and the age of the pause of the sends change with the clock alone, so a value kept from their last
 * write would be wrong.
 */
class MetricsController extends Controller
{
    private const array HEADERS = [
        'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
        'Cache-Control' => 'no-store',
    ];

    public function __invoke(Request $request, BotMetrics $metrics, LegacyBreaker $breaker, DeliveryPause $pause): Response
    {
        if (! in_array($request->method(), ['GET', 'HEAD'], true) || ! self::allows($request)) {
            throw new NotFoundHttpException;
        }

        $live = self::readable($metrics) ? self::live($breaker, $pause) : null;
        $body = $live === null ? null : self::exposition($metrics, $live);

        if ($body === null || ! self::readable($metrics)) {
            return new Response("# The metrics storage cannot be read.\n", 503, self::HEADERS);
        }

        return new Response($body, 200, self::HEADERS);
    }

    private static function allows(Request $request): bool
    {
        $token = Config::get('metrics.token');
        $allowed = Config::get('metrics.allowed_ips');
        $given = $request->bearerToken();
        $address = $request->ip();

        return is_string($token) && $token !== '' && is_string($given) && hash_equals($token, $given)
            && is_array($allowed) && $address !== null && IpUtils::checkIp($address, $allowed);
    }

    /**
     * Whether the storage answers now; the driver of the tests keeps its values in memory.
     *
     * @phpstan-impure
     */
    private static function readable(BotMetrics $metrics): bool
    {
        if (! $metrics instanceof RedisBotMetrics) {
            return true;
        }

        try {
            return (bool) Redis::connection()->ping();
        } catch (Throwable) {
            return false;
        }
    }

    /** The gauges that are right only when they are read, or `null` when the cache store does not answer. */
    private static function live(LegacyBreaker $breaker, DeliveryPause $pause): ?BotMetrics
    {
        $live = new ArrayBotMetrics;

        try {
            $openedAt = $breaker->openedAt();
            $live->gauge('legacy_breaker_open', $openedAt === null ? 0 : 1);
            $live->gauge('legacy_breaker_open_seconds', $openedAt === null ? 0 : max(0, now()->getTimestamp() - $openedAt));
            $live->gauge('llm_spend_micro_usd', LlmGateway::spentToday());
            $live->gauge('llm_spend_cap_micro_usd', LlmGateway::cap());
            $live->gauge('delivery_paused_seconds', $pause->seconds());
        } catch (Throwable) {
            return null;
        }

        return $live;
    }

    private static function exposition(BotMetrics $metrics, BotMetrics $live): string
    {
        $lines = [];

        foreach (MetricCatalogue::all() as $name => ['type' => $type, 'help' => $help, 'bounds' => $bounds]) {
            $values = $live->read($name) + $metrics->read($name);

            if ($values === []) {
                continue;
            }

            $lines[] = "# HELP {$name} ".strtr($help, ['\\' => '\\\\', "\n" => '\n']);
            $lines[] = "# TYPE {$name} {$type}";

            if ($type === 'histogram') {
                array_push($lines, ...self::histogram($name, $values, $bounds));

                continue;
            }

            foreach ($values as $field => $value) {
                $lines[] = $name.self::labels($field).' '.$value;
            }
        }

        return $lines === [] ? '' : implode("\n", $lines)."\n";
    }

    /**
     * The series of a histogram: per label set its cumulative buckets, `+Inf` last, then `_sum` in seconds and `_count`.
     * A bucket stored under a bound the catalogue no longer has counts in every later one.
     *
     * @param  array<string, int|float>  $values  the stored fields (`MetricLabels::bucket()`, `MetricLabels::sum()`)
     * @param  list<int|float>  $bounds
     * @return list<string>
     */
    private static function histogram(string $name, array $values, array $bounds): array
    {
        $series = [];

        foreach ($values as $stored => $value) {
            [$field, $part] = [...explode('|', $stored, 2), ''];
            $series[$field] ??= ['sum' => 0, 'buckets' => []];

            if ($part === 'sum') {
                $series[$field]['sum'] = $value;
            } elseif (str_starts_with($part, 'le=')) {
                $series[$field]['buckets'][] = [substr($part, 3), $value];
            }
        }

        $lines = [];

        foreach ($series as $field => ['sum' => $sum, 'buckets' => $buckets]) {
            foreach ($bounds as $bound) {
                $within = array_filter($buckets, static fn (array $bucket): bool => is_numeric($bucket[0]) && (float) $bucket[0] <= $bound);
                $lines[] = "{$name}_bucket".self::labels($field, "le=\"{$bound}\"").' '.array_sum(array_column($within, 1));
            }

            $count = array_sum(array_column($buckets, 1));
            $lines[] = "{$name}_bucket".self::labels($field, 'le="+Inf"')." {$count}";
            $lines[] = "{$name}_sum".self::labels($field).' '.($sum / 1000);
            $lines[] = "{$name}_count".self::labels($field)." {$count}";
        }

        return $lines;
    }

    /**
     * The label set of a stored field (`MetricLabels::field()`), its values escaped as the format asks, and `$last`, a
     * finished pair, at its end.
     */
    private static function labels(string $field, ?string $last = null): string
    {
        $labels = array_map(static function (string $pair): string {
            [$label, $value] = [...explode('=', $pair, 2), ''];

            return $label.'="'.strtr($value, ['\\' => '\\\\', '"' => '\"', "\n" => '\n']).'"';
        }, $field === '_' ? [] : explode(',', $field));

        if ($last !== null) {
            $labels[] = $last;
        }

        return $labels === [] ? '' : '{'.implode(',', $labels).'}';
    }
}
