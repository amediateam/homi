<?php

namespace App\Http\Middleware;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The authenticity of a Telegram webhook request (WP-50, KV-TG-001, SEC-REQ-008): the header
 * `X-Telegram-Bot-Api-Secret-Token` must equal `telegram.webhook.secret`, compared with `hash_equals` and without any
 * normalisation (Telegram sends the value exactly as `setWebhook` set it). Fail closed: a blank configured secret, a
 * configured secret that is not 32 to 256 characters of `A-Z a-z 0-9 _ -` (what `setWebhook` accepts, SEC-REQ-008),
 * a missing or empty header, or any difference answers `403` with no detail about which check failed. A previous
 * secret of another format is never taken, while the current one still is.
 *
 * During a rotation the previous secret (`telegram.webhook.secret_previous`) is accepted as well, but only from
 * `secret_rotated_at` until 300 s after it; never when the time is blank, not an absolute ISO 8601 time, or still
 * ahead. Neither secret nor the header ever reaches a log or an exception message.
 *
 * This is the first middleware of the route that acts on the request (after the limiter of the `hooks` group). The
 * framework has decoded a JSON body already, when it captured the request; nginx caps the body at 1 MB before that,
 * and the controller reads the raw content itself.
 */
class VerifyTelegramSecretToken
{
    public const string HEADER = 'X-Telegram-Bot-Api-Secret-Token';

    /**
     * An absolute ISO 8601 time: date, `T` or a space, hours and minutes, optional seconds and fraction, optional `Z` or
     * offset (none means UTC). A relative value such as `now` would otherwise parse to the moment of each request and
     * keep the previous secret valid for ever.
     */
    /** A secret `setWebhook` accepts: 1 to 256 characters of `A-Z a-z 0-9 _ -`; HOMI requires at least 32. */
    private const string SECRET_FORMAT = '/^[A-Za-z0-9_-]{32,256}$/D';

    private const string ROTATED_AT_FORMAT = '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?$/D';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $given = $request->headers->get(self::HEADER);

        if (! is_string($given) || $given === '' || ! $this->accepts($given)) {
            abort(403);
        }

        return $next($request);
    }

    private function accepts(#[\SensitiveParameter] string $given): bool
    {
        $current = Config::get('telegram.webhook.secret');
        $previous = Config::get('telegram.webhook.secret_previous');
        // A previous secret of another format is never taken, but it does not refuse the current one: a typo in a
        // rotation must not take the webhook down.
        $previous = is_string($previous) && self::wellFormed($previous) ? $previous : null;

        if (! is_string($current) || ! self::wellFormed($current)) {
            return false;
        }

        if (hash_equals($current, $given)) {
            return true;
        }

        return $previous !== null && $this->insideRotationWindow() && hash_equals($previous, $given);
    }

    private static function wellFormed(#[\SensitiveParameter] string $secret): bool
    {
        return preg_match(self::SECRET_FORMAT, $secret) === 1;
    }

    private function insideRotationWindow(): bool
    {
        $rotatedAt = Config::get('telegram.webhook.secret_rotated_at');

        if (! is_string($rotatedAt) || preg_match(self::ROTATED_AT_FORMAT, trim($rotatedAt)) !== 1) {
            return false;
        }

        try {
            $from = CarbonImmutable::parse(trim($rotatedAt), 'UTC');
        } catch (Throwable) {
            return false;
        }

        $now = CarbonImmutable::now();

        return $now->greaterThanOrEqualTo($from) && $now->lessThan($from->addSeconds(Config::integer('telegram.webhook.secret_rotation_window', 300)));
    }
}
