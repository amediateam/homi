<?php

namespace Tests\Support\Telegram;

use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\Html;

/**
 * Reads the bot catalogues and the fixtures of WP-51 (`tests/Fixtures/Bot`) for the catalogue tests: flattened keys,
 * placeholders, and the rendering of a fixture sample (`{"parts": [{"key", "params", "count"} | {"text"}], "text"}`)
 * through `BotText`. A parameter may itself be a part with a key: it is rendered first and passed as raw HTML.
 */
final class Catalogue
{
    public const string FIXTURES = __DIR__.'/../../Fixtures/Bot';

    public const string LANG = __DIR__.'/../../../lang';

    /**
     * Every text of a catalogue file under its dotted key (`bot.stale.alert`).
     *
     * @return array<string, string>
     */
    public static function flat(string $locale, string $file = 'bot'): array
    {
        return self::flatten(require self::LANG."/{$locale}/{$file}.php", $file.'.');
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<string, string>
     */
    public static function flatten(array $values, string $prefix = ''): array
    {
        $flat = [];

        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $flat += self::flatten($value, $prefix.$key.'.');
            } else {
                $flat[$prefix.$key] = (string) $value;
            }
        }

        return $flat;
    }

    /** @return list<string> the placeholder names of a text, sorted */
    public static function placeholders(string $text): array
    {
        preg_match_all('/:([a-z_]+)/', $text, $matches);
        $names = array_values(array_unique($matches[1]));
        sort($names);

        return $names;
    }

    /** @return array<string, mixed> */
    public static function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(self::FIXTURES.'/'.$name), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param  list<array<string, mixed>>  $parts */
    public static function render(array $parts, string $locale): string
    {
        return implode('', array_map(fn (array $part): string => self::part($part, $locale), $parts));
    }

    /** Rendered HTML with its entities decoded and every run of whitespace as one space (the catalogue has no tags). */
    public static function normalise(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** @param  array<string, mixed>  $part */
    private static function part(array $part, string $locale): string
    {
        if (array_key_exists('text', $part) && ! array_key_exists('key', $part)) {
            return Html::escape((string) $part['text']);
        }

        $params = [];

        foreach ($part['params'] ?? [] as $name => $value) {
            $params[$name] = is_array($value) ? Html::raw(self::part($value, $locale)) : (string) $value;
        }

        $key = substr((string) $part['key'], strlen('bot.'));

        return array_key_exists('count', $part)
            ? BotText::choice($key, (int) $part['count'], $params, $locale)
            : BotText::get($key, $params, $locale);
    }
}
