<?php

namespace Tests\Support\Telegram;

/**
 * The scanner of `BrandWordsTest` (WP-51, DEC-40): every key and value of the PHP catalogues under a `lang` directory,
 * checked for a legacy or HOMI brand word, a `t.me/` link or an `@handle` — names, links and handles come from the
 * brand layer (`config/brand.php`), never from a catalogue. Pure PHP, no application.
 */
final class BrandWordScanner
{
    /** Patterns compared without case, with the reason each one names. */
    public const array PATTERNS = [
        '/kvadro/iu' => 'legacy brand',
        '/homi/iu' => 'HOMI brand',
        '/t\.me\//iu' => 't.me link',
        '/@\p{L}/u' => '@handle',
    ];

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
                foreach ([$key, $value] as $subject) {
                    foreach (self::PATTERNS as $pattern => $reason) {
                        if (preg_match_all($pattern, $subject, $matches) > 0) {
                            foreach (array_unique($matches[0]) as $match) {
                                $findings[] = "{$file}:{$key}: {$reason} «{$match}»";
                            }
                        }
                    }
                }
            }
        }

        return array_values(array_diff(array_unique($findings), $allowed));
    }
}
