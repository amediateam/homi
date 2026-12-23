<?php

namespace App\Telegram\DeepLinks;

use App\Support\Brand;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The addresses of the bot's `web_app` buttons (WP-52, "Mini App addresses"; SEC-REQ-019): built from
 * `Brand::miniAppUrl()` only. `listing()` appends `listing=<number>` and `radar()` `radar=<id>` (DEC-61), with `?` or,
 * when the address already has a query, `&`; the Mini App redirects them to their routes. `ownerNew()` also marks the
 * bot's greeting (`from=greeting`, WP-93), which the Mini App reports as `owner_entry`. Each answers null while the
 * address is empty or not `https` — the handler then sends its text without the button — and the first such answer of
 * an hour logs `bot.miniapp.unset` as an error.
 */
final class MiniAppUrl
{
    private const int WARN_SECONDS = 3600;

    public static function home(): ?string
    {
        return self::base();
    }

    public static function listing(int $number): ?string
    {
        return $number > 0 ? self::with('listing', (string) $number) : null;
    }

    /** @param  string  $id  a radar id (a ULID in HOMI, an integer in legacy) */
    public static function radar(string $id): ?string
    {
        return preg_match('/^[0-9A-Za-z]{1,32}$/D', $id) === 1 ? self::with('radar', $id) : null;
    }

    public static function ownerNew(): ?string
    {
        $url = self::with('owner', 'new');

        return $url === null ? null : $url.'&from=greeting';
    }

    public static function startApp(string $param): ?string
    {
        $username = Brand::botUsername();

        return $username !== null && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $param) === 1
            ? 'https://t.me/'.$username.'?startapp='.$param
            : null;
    }

    private static function with(string $key, string $value): ?string
    {
        $base = self::base();

        return $base === null ? null : $base.(str_contains($base, '?') ? '&' : '?').$key.'='.$value;
    }

    private static function base(): ?string
    {
        $url = Brand::miniAppUrl();

        if ($url === null && Cache::add('bot:miniapp_unset', 1, self::WARN_SECONDS)) {
            Log::error('bot.miniapp.unset');
        }

        return $url;
    }
}
