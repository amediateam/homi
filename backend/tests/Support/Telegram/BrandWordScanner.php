<?php

namespace Tests\Support\Telegram;

/**
 * The scanner of `BrandWordsTest` (WP-51, DEC-40): every key and value of the PHP catalogues under a `lang` directory,
 * checked (keys for words, links and handles; values for all) for a legacy or HOMI brand word (also «квадро»), a `t.me/` link, an `@handle`, an `http(s)://` address
 * outside HOMI's hosts or a bare domain — names, links and handles come from the
 * brand layer (`config/brand.php`), never from a catalogue. Pure PHP, no application.
 */
final class BrandWordScanner
{
    /** Patterns compared without case, with the reason each one names. */
    public const array PATTERNS = [
        '/kvadro|квадро/iu' => 'legacy brand',
        '/homi/iu' => 'HOMI brand',
        '/t\.me\//iu' => 't.me link',
        '/@\p{L}[\p{L}\p{N}_]*/u' => '@handle',
        '~https?://[^\s"\'«»<>]+~iu' => 'address',
        '~(?<![\p{L}\p{N}@./_-])(?:[a-z0-9-]+\.)+(?:uz|app|com|ru|org|net|io|me|dev|bot|loc|test)(?![\p{L}\p{N}_-])~iu' => 'domain',
    ];

    /** The hosts an address may name: HOMI's own (its subdomains included). */
    public const array HOMI_HOSTS = ['homi.uz', 'homi.loc', 'homi.test'];

    /**
     * Each finding as `<locale>/<file>:<key>: <reason> «<match>»`, minus the allowed ones.
     *
     * @param  list<string>  $allowed  findings that are accepted, written as the scanner reports them
     * @return list<string>
     */
    public static function scan(string $langDirectory, array $allowed = []): array
    {
        $findings = [];

        foreach (glob($langDirectory.'/*/*.php') ?: [] as $path) {
            $file = basename(dirname($path)).'/'.basename($path, '.php');
            $values = require $path;

            foreach (Catalogue::flatten(is_array($values) ? $values : []) as $key => $value) {
                foreach (['key' => $key, 'value' => $value] as $part => $subject) {
                    foreach (self::PATTERNS as $pattern => $reason) {
                        if (($part === 'value' || ! in_array($reason, ['address', 'domain'], true)) && preg_match_all($pattern, $subject, $matches) > 0) {
                            foreach (array_unique($matches[0]) as $match) {
                                if ($reason !== 'address' || ! self::isHomiAddress($match)) {
                                    $findings[] = "{$file}:{$key}: {$reason} «{$match}»";
                                }
                            }
                        }
                    }
                }
            }
        }

        return array_values(array_diff(array_unique($findings), $allowed));
    }

    private static function isHomiAddress(string $address): bool
    {
        $host = strtolower((string) parse_url($address, PHP_URL_HOST));

        foreach (self::HOMI_HOSTS as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.'.$allowed)) {
                return true;
            }
        }

        return false;
    }
}
