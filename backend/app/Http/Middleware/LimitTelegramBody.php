<?php

namespace App\Http\Middleware;

use App\Telegram\Client\TelegramBotIdentity;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Symfony\Component\HttpFoundation\Response;

/**
 * The body limits of the Telegram webhook (WP-50, KV-TG-001), after the secret check: a declared `Content-Length`
 * above `telegram.webhook.max_body_bytes` answers `413`; a media type other than `application/json` (parameters such
 * as `charset` allowed) answers `415`; a body without a declared length that turns out longer than the limit answers
 * `413` as well. nginx enforces `client_max_body_size 1m` in front of the application, which decodes a JSON body when
 * it captures the request; these answers keep an oversized or foreign body away from the ledger.
 */
class LimitTelegramBody
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $bot = TelegramBotIdentity::forRequest($request);
        $limit = Config::integer($bot->webhookKey('max_body_bytes'), 1024 * 1024);
        $declared = $request->server->get('CONTENT_LENGTH', $request->headers->get('Content-Length'));

        if (is_numeric($declared) && (int) $declared > $limit) {
            abort(413);
        }

        if (! $this->isJson($request->headers->get('Content-Type'))) {
            abort(415);
        }

        if (strlen($request->getContent()) > $limit) {
            abort(413);
        }

        return $next($request);
    }

    private function isJson(?string $contentType): bool
    {
        if ($contentType === null) {
            return false;
        }

        return strtolower(trim(explode(';', $contentType, 2)[0])) === 'application/json';
    }
}
