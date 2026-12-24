<?php

namespace App\Http\Middleware;

use App\Services\Telegram\Metrics\BotMetrics;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Counts every answer of a v1 route by status class (WP-70): `api_responses_total{status}`, `2xx` … `5xx`, one write per
 * request. The publish of an owner listing and the contact request are counted a second time by result
 * (`owner_publish_total`, `contact_request_total`): `ok`, `refused` (any `4xx`, the limiter's `429` and a closed cabinet
 * too), `unavailable` (`503`) or `error` (any other `5xx`).
 *
 * The count runs after the answer was sent, and also for an answer another middleware gave or an exception became. An
 * address without a route is not counted. The labels are fixed words: never a path, a listing or a user.
 */
class RecordApiMetrics
{
    public function __construct(private readonly BotMetrics $metrics) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $status = $response->getStatusCode();
        $this->metrics->increment('api_responses_total', ['status' => intdiv($status, 100).'xx']);

        if ($request->routeIs('api.v1.owner.listings.publish')) {
            $this->metrics->increment('owner_publish_total', ['result' => self::resultOf($status)]);
        } elseif ($request->routeIs('api.v1.listings.contact-request.store')) {
            $this->metrics->increment('contact_request_total', ['result' => self::resultOf($status)]);
        }
    }

    private static function resultOf(int $status): string
    {
        return match (true) {
            $status < 400 => 'ok',
            $status < 500 => 'refused',
            $status === Response::HTTP_SERVICE_UNAVAILABLE => 'unavailable',
            default => 'error',
        };
    }
}
