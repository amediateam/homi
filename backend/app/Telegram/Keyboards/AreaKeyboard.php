<?php

namespace App\Telegram\Keyboards;

use App\Services\Sources\Data\CityData;
use App\Services\Sources\Data\NamedCode;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\CityNames;
use Closure;
use Collator;

/**
 * The keyboard of the wizard's area step (WP-54, step 4; BOT-040, BTN-011 … BTN-017):
 *
 * 1. the cities of the reference data, the current one ticked (`ct:<position>`): three per row, two when there are more
 *    than six, whose region names a third of the width would cut (WP-97);
 * 2. for a city with zones, `🏛 Центр` · `🏙 Ближе к центру` (`zn:center`, `zn:near_center`), and for a city with a metro
 *    `🚇 Рядом с метро (до ~1 км)` (`zn:metro`), ticked while on;
 * 3. the city's districts, two per row, alphabetical in the user's language, ticked ones `✅` (`ds:<position>`);
 * 4. `<Город> целиком` (DEC-54: `wizard.area.whole_city` with the city's name; `wc`), ticked while no district and no
 *    zone is chosen, and `Готово (N)` (`dn`).
 *
 * A city or a district travels as its position in the list the step rendered, in base 36, so every `callback_data`
 * stays short whatever the code's length; the step keeps the lists and resolves a press against them.
 */
final class AreaKeyboard
{
    /** The longest list of cities shown three per row. */
    private const int SHORT_LIST = 6;

    /**
     * @param  list<CityData>  $cities
     * @param  list<NamedCode>  $districts  in the order of `sorted()`
     * @param  list<string>  $chosen  the ticked district codes
     * @param  list<string>  $zones  the zones on
     * @param  Closure(string, ?string): string  $data  the callback data of an operation and its value
     */
    public static function for(array $cities, CityData $city, array $districts, array $chosen, array $zones, bool $nearMetro, string $locale, Closure $data): InlineKeyboard
    {
        $keyboard = InlineKeyboard::make()->maxPerRow(count($cities) > self::SHORT_LIST ? 2 : 3);

        foreach ($cities as $position => $candidate) {
            $keyboard->callback(CityNames::name($candidate->code, $candidate->name, $locale), $data('ct', CallbackCodec::toBase36($position)))->selected($candidate->code === $city->code);
        }

        $keyboard->row()->maxPerRow(2);
        $offered = array_map(static fn (NamedCode $zone): string => $zone->code, $city->zones);

        foreach (['center' => 'zone_center', 'near_center' => 'zone_near_center'] as $zone => $label) {
            if (in_array($zone, $offered, true)) {
                $keyboard->callback(BotText::plain('wizard.area.'.$label, [], $locale), $data('zn', $zone))->selected(in_array($zone, $zones, true));
            }
        }

        if ($city->hasMetro) {
            $keyboard->row()->callback(BotText::plain('wizard.area.near_metro', [], $locale), $data('zn', 'metro'))->selected($nearMetro);
        }

        $keyboard->row();

        foreach ($districts as $position => $district) {
            $keyboard->callback($district->name, $data('ds', CallbackCodec::toBase36($position)))->selected(in_array($district->code, $chosen, true));
        }

        return $keyboard->row()
            ->callback(self::wholeCity($city, $locale), $data('wc', null))->selected($chosen === [] && $zones === [])
            ->callback(BotText::plain('wizard.area.done', ['n' => (string) count($chosen)], $locale), $data('dn', null));
    }

    /** `<Город> целиком` (DEC-54), the city's name from the catalogue or the reference data (`CityNames`). */
    public static function wholeCity(CityData $city, string $locale): string
    {
        return BotText::plain('wizard.area.whole_city', ['city' => CityNames::name($city->code, $city->name, $locale)], $locale);
    }

    /**
     * The districts in alphabetical order of their names in the locale (BR-BOT-026).
     *
     * @param  list<NamedCode>  $districts
     * @return list<NamedCode>
     */
    public static function sorted(array $districts, string $locale): array
    {
        $collator = new Collator(['ru' => 'ru_RU', 'uz' => 'uz_Latn_UZ', 'en' => 'en_US'][$locale] ?? 'ru_RU');
        usort($districts, static fn (NamedCode $a, NamedCode $b): int => (int) $collator->compare($a->name, $b->name));

        return $districts;
    }
}
