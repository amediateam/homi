<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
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
 */
class MetricsController extends Controller
{
    private const array HEADERS = [
        'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
        'Cache-Control' => 'no-store',
    ];

    public function __invoke(Request $request, BotMetrics $metrics): Response
    {
        if (! in_array($request->method(), ['GET', 'HEAD'], true) || ! self::allows($request)) {
            throw new NotFoundHttpException;
        }

        $body = self::readable($metrics) ? self::exposition($metrics) : null;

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

    private static function exposition(BotMetrics $metrics): string
    {
        $lines = [];

        foreach (MetricCatalogue::all() as $name => ['type' => $type, 'help' => $help]) {
            $values = $metrics->read($name);

            if ($values === []) {
                continue;
            }

            $lines[] = "# HELP {$name} ".strtr($help, ['\\' => '\\\\', "\n" => '\n']);
            $lines[] = "# TYPE {$name} {$type}";

            foreach ($values as $field => $value) {
                $lines[] = $name.self::labels($field).' '.$value;
            }
        }

        return $lines === [] ? '' : implode("\n", $lines)."\n";
    }

    /** The label set of a stored field (`MetricLabels::field()`), its values escaped as the format asks. */
    private static function labels(string $field): string
    {
        if ($field === '_') {
            return '';
        }

        $labels = array_map(static function (string $pair): string {
            [$label, $value] = [...explode('=', $pair, 2), ''];

            return $label.'="'.strtr($value, ['\\' => '\\\\', '"' => '\"', "\n" => '\n']).'"';
        }, explode(',', $field));

        return '{'.implode(',', $labels).'}';
    }
}
