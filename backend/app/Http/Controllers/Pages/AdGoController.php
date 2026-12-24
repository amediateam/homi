<?php

namespace App\Http\Controllers\Pages;

use App\Http\Controllers\Controller;
use App\Models\AdClick;
use App\Services\Ads\MetaAds;
use App\Support\Brand;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * `GET /go/{code}` (WP-63, DEC-122): the link of a Meta ad, a `302` into HOMI's bot with no page, no session and no
 * cookie. The target is always `https://t.me/<the configured bot>`, so the link is no open redirect.
 *
 * | Code                                | Click                                                  | Target's payload      | Recorded      |
 * | ----------------------------------- | ------------------------------------------------------ | --------------------- | ------------- |
 * | no campaign (`MetaAds::isCampaign`) | any                                                    | none                  | nothing       |
 * | a campaign                          | Meta ads off, no usable `fbclid`, or over the limit    | `go_<code>`           | nothing       |
 * | a campaign                          | on, a valid `fbclid`                                   | `go_<code>--c<token>` | one `AdClick` |
 *
 * The limits are counted here, not by a middleware: 120 a minute per address (per /64 network of IPv6, which one
 * connection owns) and 300 a minute together, which bounds the table, since a campaign and an `fbclid` are easily
 * invented. A person over a limit still reaches the bot. So does one whose click could not be stored; that failure is reported without the click's data. The `fbclid` is kept as
 * it came or not at all, since Meta reads it by case. Every answer carries `HEADERS`. The click's data never reaches a
 * log or Telescope (`TelescopeServiceProvider` drops the request, `PersonalWrites` maps a failed query).
 */
class AdGoController extends Controller
{
    /** The headers of every answer. */
    public const array HEADERS = [
        'Cache-Control' => 'no-store',
        'Referrer-Policy' => 'no-referrer',
    ];

    private const int CLICKS_PER_MINUTE = 120;

    private const int ALL_CLICKS_PER_MINUTE = 300;

    public function __invoke(Request $request, string $code, MetaAds $ads): Response
    {
        $bot = Brand::botUsername();

        if ($bot === null) {
            return new Response('', 503, self::HEADERS);
        }

        $target = 'https://t.me/'.$bot;

        if ($ads->isCampaign($code)) {
            $token = $this->record($request, $code, $ads);
            $target .= '?start=go_'.$code.($token === null ? '' : '--c'.$token);
        }

        return new Response('', 302, ['Location' => $target] + self::HEADERS);
    }

    /** Stores the click and answers its token, or null when nothing is recorded: a `HEAD` is a link checker, no click. */
    private function record(Request $request, string $code, MetaAds $ads): ?string
    {
        try {
            $fbclid = $request->query('fbclid');
            $ip = $request->ip();

            if (! $request->isMethod('GET') || ! $ads->enabled() || $ip === null || ! is_string($fbclid) || preg_match('/^[A-Za-z0-9_-]{1,500}$/D', $fbclid) !== 1) {
                return null;
            }

            if (! RateLimiter::attempt('ads-go:'.self::network($ip), self::CLICKS_PER_MINUTE, fn (): bool => true, 60)
                || ! RateLimiter::attempt('ads-go:all', self::ALL_CLICKS_PER_MINUTE, fn (): bool => true, 60)) {
                return null;
            }

            return AdClick::query()->create([
                'token' => AdClick::randomKey(),
                'event_key' => AdClick::randomKey(),
                'campaign' => $code,
                'fbclid' => $fbclid,
                'ip' => $ip,
                'user_agent' => mb_substr(mb_scrub((string) $request->userAgent(), 'UTF-8'), 0, 512, 'UTF-8'),
                'clicked_at' => now(),
            ])->token;
        } catch (Throwable $failure) {
            report($failure);

            return null;
        }
    }

    /** What one address is counted as: an IPv4 address itself, an IPv6 address by its /64 network. */
    private static function network(string $ip): string
    {
        $bytes = inet_pton($ip);

        return $bytes !== false && strlen($bytes) === 16 ? bin2hex(substr($bytes, 0, 8)) : $ip;
    }
}
