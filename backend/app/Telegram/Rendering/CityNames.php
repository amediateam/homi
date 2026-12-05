<?php

namespace App\Telegram\Rendering;

/**
 * A city's name in the bot (WP-52, fix of LB-BOT-013): the catalogue value `bot.city_names.<code>` of the locale when
 * the key exists, otherwise the name the reference data gave — so the English welcome says `Tashkent` and `Kokand`
 * whatever spelling the listing source answers.
 */
final class CityNames
{
    public static function name(string $cityCode, string $referenceName, string $locale): string
    {
        $key = 'city_names.'.$cityCode;

        return preg_match('/^[a-z0-9_]{1,32}$/D', $cityCode) === 1 && BotText::has($key, $locale) ? BotText::plain($key, [], $locale) : $referenceName;
    }

    /**
     * The catalogue's cities in its order, for a welcome without reference data.
     *
     * @return list<string>
     */
    public static function catalogue(string $locale): array
    {
        $names = __('bot.city_names', [], $locale);

        return is_array($names) ? array_values(array_filter($names, is_string(...))) : [];
    }
}
