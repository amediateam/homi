<?php

namespace App\Support;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * Typed access to `config/brand.php` (WP-51, DEC-40): the product name, the bot and support handles and the addresses
 * every bot text and button takes from the brand layer, so no catalogue value names the product, a bot or a domain.
 *
 * A handle is a Telegram username (`[A-Za-z][A-Za-z0-9_]{4,31}`, an optional leading `@` in the config); anything else
 * is unusable and answered as empty, so no link is built from it. An address is used only when it is `https` with a
 * host. The support contact may be unset until the product owner names it: `support()` is then empty and logs one
 * warning per process. No value here is personal data.
 */
final class Brand
{
    private const string USERNAME = '/^[A-Za-z][A-Za-z0-9_]{4,31}$/D';

    /** The landing's privacy page of each language (`sitePaths.privacy` of `@homi/config`). */
    private const array PRIVACY_PATHS = ['ru' => '/privacy/', 'uz' => '/uz/privacy/', 'en' => '/en/privacy/'];

    /** Whether the unset support contact was reported in this process. */
    private static bool $supportWarned = false;

    public static function name(): string
    {
        $name = Config::get('brand.name');

        return is_string($name) && $name !== '' ? $name : 'HOMI';
    }

    /** The company that runs HOMI, without its legal form (`HOMITECH`). */
    public static function operator(): string
    {
        $operator = Config::get('brand.operator');

        return is_string($operator) && $operator !== '' ? $operator : 'HOMITECH';
    }

    /** `@<bot username>`, or an empty string when it is unset or unusable. */
    public static function bot(): string
    {
        $username = self::botUsername();

        return $username === null ? '' : '@'.$username;
    }

    /** The bot's username without `@`, for links built in code (`t.me/<bot>?start=…`), or null. */
    public static function botUsername(): ?string
    {
        return self::username(Config::get('brand.bot_username'));
    }

    /** `@<support username>`, or an empty string and one warning per process when it is unset or unusable. */
    public static function support(): string
    {
        $username = self::supportUsername();

        return $username === null ? '' : '@'.$username;
    }

    /** The support contact's `https://t.me/<username>` for the support button, or null when it is unset. */
    public static function supportUrl(): ?string
    {
        $username = self::supportUsername();

        return $username === null ? null : 'https://t.me/'.$username;
    }

    /** The host of the site, lower-cased (`homi.uz`), for `:site`; empty when the address is unusable. */
    public static function site(): string
    {
        $url = self::siteUrl();

        return $url === null ? '' : strtolower((string) parse_url($url, PHP_URL_HOST));
    }

    public static function siteUrl(): ?string
    {
        return self::https(Config::get('brand.site_url'));
    }

    public static function miniAppUrl(): ?string
    {
        return self::https(Config::get('brand.miniapp_url'));
    }

    /**
     * The privacy page for a language (WP-56 R7): a configured `brand.privacy_url` for every language, else the site's
     * page of the language, the Russian one for no or an unknown language. Null when the address in use is unusable.
     */
    public static function privacyUrl(?string $locale = null): ?string
    {
        $configured = Config::get('brand.privacy_url');

        if (is_string($configured) && trim($configured) !== '') {
            return self::https($configured);
        }

        $site = self::siteUrl();

        return $site === null ? null : rtrim($site, '/').(self::PRIVACY_PATHS[$locale ?? 'ru'] ?? self::PRIVACY_PATHS['ru']);
    }

    /** Lets the next unset support contact be reported again (tests). */
    public static function forgetWarnings(): void
    {
        self::$supportWarned = false;
    }

    private static function supportUsername(): ?string
    {
        $username = self::username(Config::get('brand.support_username'));

        if ($username === null && ! self::$supportWarned) {
            self::$supportWarned = true;
            Log::warning('brand.support_unset: TELEGRAM_SUPPORT_USERNAME is unset or not a Telegram username; texts show no support contact.');
        }

        return $username;
    }

    private static function username(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $name = ltrim(trim($raw), '@');

        return preg_match(self::USERNAME, $name) === 1 ? $name : null;
    }

    private static function https(mixed $raw): ?string
    {
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $url = trim($raw);
        $parts = parse_url($url);

        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return $url;
    }
}
