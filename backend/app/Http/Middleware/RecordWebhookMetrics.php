<?php

namespace App\Http\Middleware;

use App\Services\Telegram\Metrics\BotMetrics;
use App\Services\Telegram\Metrics\MetricLabels;
use App\Telegram\Client\TelegramBotIdentity;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Counts every answer of the webhook routes by status (WP-50, KV-TG-059): `webhook_requests_total{status}`. The
 * outermost middleware of the `hooks` group, so the limiter's `429`, the secret's `403`, the body limits' `413` and
 * `415`, the controller's `200` and `400` and a ledger's `5xx` are all counted; the route pipeline renders an
 * exception into its response before this middleware sees it, and one that escapes anyway is counted as `500` and
 * rethrown. The only label is the status code: never a chat, a user or an address.
 *
 * After the answer was sent it also records how long the request took, `webhook_ack_seconds` (WP-70): from the moment the
 * web server handed it to PHP, so the start of the framework counts too.
 */
class RecordWebhookMetrics
{
    public function __construct(private readonly BotMetrics $metrics) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $metric = MetricLabels::forBot(TelegramBotIdentity::forRequest($request)->key, 'webhook_requests_total');

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            $this->metrics->increment($metric, ['status' => '500']);

            throw $e;
        }

        $this->metrics->increment($metric, ['status' => (string) $response->getStatusCode()]);

        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        $started = $request->server('REQUEST_TIME_FLOAT');

        if (is_numeric($started)) {
            $this->metrics->observe(MetricLabels::forBot(TelegramBotIdentity::forRequest($request)->key, 'webhook_ack_seconds'), microtime(true) - (float) $started);
        }
    }
}
