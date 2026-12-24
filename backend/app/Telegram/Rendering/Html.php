<?php

namespace App\Telegram\Rendering;

use App\Support\Brand;
use Illuminate\Support\HtmlString;

/**
 * The one place the bot escapes text and builds Telegram HTML (WP-51, SEC-REQ-020). Every method that takes a `string`
 * escapes it; an `HtmlString` (from `raw()` or another method here) is trusted as it is. Catalogue values carry no
 * tags: renderers apply bold, italic and quotes with these methods.
 *
 * `link()` builds `<a>` only for an `https` address without a user part on the allow-list — `t.me`, the Mini App's
 * host, the site's host — and shows anything else as plain text. `truncate()` counts what Telegram counts: the visible
 * text after the entities are parsed, in UTF-16 code units (4 096 for a text, 1 024 for a caption). Entities are
 * HTML 4.01's — a quote in an address is `&quot;` or `&#039;` — since Telegram knows only `&lt;`, `&gt;`, `&amp;`,
 * `&quot;` and numeric entities, never `&apos;`.
 */
final class Html
{
    public const int TEXT_LIMIT = 4096;

    public const int CAPTION_LIMIT = 1024;

    private const string ELLIPSIS = '…';

    /** `&`, `<` and `>` as entities; quotes stay (they need escaping only inside an attribute). */
    public static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8');
    }

    public static function raw(string $html): HtmlString
    {
        return new HtmlString($html);
    }

    public static function bold(string|HtmlString $text): HtmlString
    {
        return new HtmlString('<b>'.self::html($text).'</b>');
    }

    public static function italic(string|HtmlString $text): HtmlString
    {
        return new HtmlString('<i>'.self::html($text).'</i>');
    }

    public static function expandableQuote(string|HtmlString $text): HtmlString
    {
        return new HtmlString('<blockquote expandable>'.self::html($text).'</blockquote>');
    }

    /** A link to an allowed `https` address, or the text alone. */
    public static function link(string $url, string|HtmlString $text): HtmlString
    {
        if (! self::allowed($url)) {
            return new HtmlString(self::html($text));
        }

        return new HtmlString('<a href="'.htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8').'">'.self::html($text).'</a>');
    }

    /** Whether `link()` would link the address. */
    public static function allowed(string $url): bool
    {
        $parts = parse_url($url);

        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return false;
        }

        $host = strtolower($parts['host'] ?? '');

        return $host !== '' && in_array($host, self::allowedHosts(), true);
    }

    /** The visible length of the HTML as Telegram counts it: UTF-16 code units of the text after the entities are parsed. */
    public static function length(string $html): int
    {
        return array_sum(array_column(self::tokens($html), 1));
    }

    /**
     * Cuts the HTML so that its visible text is at most `$limit` UTF-16 code units, ending with `…`; never inside a tag,
     * an entity or a surrogate pair; open tags are closed in order. A text within the limit is returned unchanged.
     */
    public static function truncate(string $html, int $limit = self::TEXT_LIMIT): string
    {
        $tokens = self::tokens($html);

        if (array_sum(array_column($tokens, 1)) <= $limit) {
            return $html;
        }

        $budget = max(0, $limit - 1);
        $used = 0;
        $out = '';
        $open = [];

        foreach ($tokens as [$token, $units, $tag]) {
            if ($tag !== null) {
                if (str_starts_with($token, '</')) {
                    array_pop($open);
                } else {
                    $open[] = $tag;
                }

                $out .= $token;

                continue;
            }

            if ($used + $units > $budget) {
                break;
            }

            $used += $units;
            $out .= $token;
        }

        $out .= self::ELLIPSIS;

        foreach (array_reverse($open) as $tag) {
            $out .= '</'.$tag.'>';
        }

        return $out;
    }

    /** The length Telegram counts for the HTML: its visible text after the entities are parsed, in UTF-16 code units. */
    public static function visibleLength(string $html): int
    {
        return array_sum(array_column(self::tokens($html), 1));
    }

    /** The visible text of HTML built here: its tags gone, its entities decoded. */
    public static function plain(string $html): string
    {
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML401, 'UTF-8');
    }

    private static function html(string|HtmlString $text): string
    {
        return $text instanceof HtmlString ? $text->toHtml() : self::escape($text);
    }

    /** @return list<string> */
    private static function allowedHosts(): array
    {
        $hosts = ['t.me'];

        foreach ([Brand::miniAppUrl(), Brand::siteUrl()] as $url) {
            $host = $url === null ? '' : strtolower((string) parse_url($url, PHP_URL_HOST));

            if ($host !== '') {
                $hosts[] = $host;
            }
        }

        return $hosts;
    }

    /**
     * The HTML as tags, entities and single code points, each with its visible length in UTF-16 units and, for a tag,
     * its name.
     *
     * @return list<array{0: string, 1: int, 2: string|null}>
     */
    private static function tokens(string $html): array
    {
        preg_match_all('~<(/?)([a-z][a-z0-9-]*)[^>]*>|&(?:#\d+|#x[0-9a-f]+|[a-z]+);|.~uis', $html, $matches, PREG_SET_ORDER);
        $tokens = [];

        foreach ($matches as $match) {
            $token = $match[0];

            if (($match[2] ?? '') !== '') {
                $tokens[] = [$token, 0, strtolower($match[2])];
            } elseif ($token[0] === '&' && strlen($token) > 1) {
                $tokens[] = [$token, 1, null];
            } else {
                $tokens[] = [$token, mb_ord($token, 'UTF-8') > 0xFFFF ? 2 : 1, null];
            }
        }

        return $tokens;
    }
}
