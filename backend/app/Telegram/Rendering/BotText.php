<?php

namespace App\Telegram\Rendering;

use App\Support\Brand;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HtmlString;

/**
 * The bot's translator (WP-51) over `lang/{ru,uz,en}/bot.php`: `get('stale.alert', $params, $locale)` reads
 * `bot.stale.alert`. The result is Telegram HTML:
 *
 * - the catalogue line is escaped, and so is every parameter unless it is an `HtmlString` (`Html::raw()`, `Html::bold()`
 *   …); numbers are passed as text, formatted by the caller with `BotFormat`;
 * - `:brand`, `:bot`, `:support`, `:site` and `:operator` are filled from the brand layer on every call; a parameter of the same name
 *   is ignored;
 * - `choice()` picks the plural form of the language (three in `ru`, one in `uz`, two in `en`) and fills `:count` with
 *   the grouped number;
 * - a key that is missing, or names a group instead of a text, throws `MissingBotText` under `testing`; elsewhere it
 *   falls back to `ru` with one warning per key and process, and a key missing in `ru` too answers its own name.
 */
final class BotText
{
    /** The brand placeholders and the `Brand` method that fills each. */
    private const array BRAND = ['brand' => 'name', 'bot' => 'bot', 'support' => 'support', 'site' => 'site', 'operator' => 'operator'];

    /** @var array<string, true> the keys reported missing in this process */
    private static array $warned = [];

    /** @param  array<string, string|int|float|HtmlString>  $params */
    public static function get(string $key, array $params = [], string $locale = 'ru'): string
    {
        $line = self::line($key, $locale);

        return $line === null ? self::fullKey($key) : self::fill($line, $params);
    }

    /**
     * The text as plain text, for the places Telegram does not parse as HTML: a button label and the text of a toast or
     * an alert (`answerCallbackQuery`). The same text as `get()`, with its entities decoded.
     *
     * @param  array<string, string|int|float|HtmlString>  $params
     */
    public static function plain(string $key, array $params = [], string $locale = 'ru'): string
    {
        return html_entity_decode(self::get($key, $params, $locale), ENT_QUOTES | ENT_HTML401, 'UTF-8');
    }

    /** @param  array<string, string|int|float|HtmlString>  $params */
    public static function choice(string $key, int $count, array $params = [], string $locale = 'ru'): string
    {
        $line = self::line($key, $locale, $used);

        if ($line === null) {
            return self::fullKey($key);
        }

        $form = app('translator')->getSelector()->choose($line, $count, $used);

        return self::fill($form, ['count' => BotFormat::number($count, $used), ...$params]);
    }

    /** Whether the key holds a text in the locale itself, without any fallback. */
    public static function has(string $key, string $locale): bool
    {
        return Lang::has(self::fullKey($key), $locale, false) && is_string(Lang::get(self::fullKey($key), [], $locale, false));
    }

    /** Lets the next missing key be reported again (tests). */
    public static function forgetWarnings(): void
    {
        self::$warned = [];
    }

    /**
     * The raw line of the key in the locale, or in `ru` after a warning; null when `ru` has none either.
     *
     * @param-out string $used the locale whose line was taken
     */
    private static function line(string $key, string $locale, ?string &$used = null): ?string
    {
        $full = self::fullKey($key);
        $used = $locale;

        if (self::has($key, $locale)) {
            return (string) Lang::get($full, [], $locale, false);
        }

        if (app()->environment('testing')) {
            throw MissingBotText::of($full, $locale);
        }

        if (! isset(self::$warned[$full])) {
            self::$warned[$full] = true;
            Log::warning('bot.text.missing', ['key' => $full, 'locale' => $locale]);
        }

        $used = 'ru';

        return $locale !== 'ru' && self::has($key, 'ru') ? (string) Lang::get($full, [], 'ru', false) : null;
    }

    /** @param  array<string, string|int|float|HtmlString>  $params */
    private static function fill(string $line, array $params): string
    {
        $replace = [];

        foreach ($params as $name => $value) {
            if (! isset(self::BRAND[$name])) {
                $replace[':'.$name] = $value instanceof HtmlString ? $value->toHtml() : Html::escape((string) $value);
            }
        }

        foreach (self::BRAND as $name => $method) {
            if (str_contains($line, ':'.$name)) {
                $replace[':'.$name] = Html::escape(Brand::{$method}());
            }
        }

        return strtr(Html::escape($line), $replace);
    }

    private static function fullKey(string $key): string
    {
        return str_starts_with($key, 'bot.') ? $key : 'bot.'.$key;
    }
}
