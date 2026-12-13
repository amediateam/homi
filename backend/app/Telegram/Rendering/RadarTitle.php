<?php

namespace App\Telegram\Rendering;

use App\Exceptions\Sources\SourceUnavailable;
use App\Models\Radar;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Data\CityData;
use App\Services\Sources\Data\ReferenceData;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;

/**
 * A radar's title in the bot (TXT-BOT-059, owned by WP-55, which extends this class): `<сделка> · <объект> ·
 * <комнаты> · <город> · <район> +N · <бюджет>`, e.g. `Аренда · квартира · 2 комн. · Ташкент · Юнусабад +1 · до
 * $800/мес`. A part the filters leave open is left out. City and district names come from the reference data
 * (`source.reference`, read once per call of `many()`), the city through `CityNames`; a source that is down leaves the
 * codes. WP-53 shows it on the radar choice of «Скрыть похожие». Plain text: the keyboard escapes nothing.
 *
 * WP-55 names a radar with it on `/subs`, the radar card and the delete confirmation: `for()` titles a filter object
 * (the same words as a stored radar's), and `button()` cuts a title to 60 characters with `…` for a list button
 * (BR-BOT-065).
 */
final class RadarTitle
{
    /** The longest title on a button of the radar list (characters). */
    public const int BUTTON_MAX = 60;

    /** The wizard's object label of each property type. */
    private const array OBJECTS = ['apartment' => 'flat', 'house' => 'house', 'room' => 'room', 'commercial' => 'commercial', 'land' => 'land'];

    /** The budget's wording by deal. */
    private const array BUDGETS = ['rent_long' => 'budget_month', 'rent_daily' => 'budget_day', 'sale' => 'budget_total'];

    public static function of(Radar $radar, string $locale, bool $noWait = false): string
    {
        return self::many([$radar], $locale, $noWait)[$radar->id];
    }

    /** The title of a filter object (TXT-BOT-059), as `of()` words a radar stored with it. */
    public static function for(SearchFilters $filters, string $locale): string
    {
        return self::title($filters->toArray(), self::reference($locale), $locale);
    }

    /** A title as a list button shows it: at most `BUTTON_MAX` characters, a longer one cut with `…`. */
    public static function button(string $title): string
    {
        return mb_strlen($title) > self::BUTTON_MAX ? mb_substr($title, 0, self::BUTTON_MAX - 1).'…' : $title;
    }

    /**
     * @param  list<Radar>  $radars
     * @return array<string, string> radar id => title
     */
    public static function many(array $radars, string $locale, bool $noWait = false): array
    {
        $reference = self::reference($locale, $noWait);
        $titles = [];

        foreach ($radars as $radar) {
            $titles[$radar->id] = self::title($radar->filters, $reference, $locale);
        }

        return $titles;
    }

    /** @param  array<string, mixed>  $filters */
    private static function title(array $filters, ?ReferenceData $reference, string $locale): string
    {
        $deal = is_string($filters['deal'] ?? null) ? $filters['deal'] : 'rent_long';
        $city = is_string($filters['city'] ?? null) ? $filters['city'] : '';
        $cityData = null;

        foreach ($reference->cities ?? [] as $candidate) {
            if ($candidate->code === $city) {
                $cityData = $candidate;
            }
        }

        $parts = [
            BotText::has('wizard.context.deal.'.$deal, $locale) ? BotText::plain('wizard.context.deal.'.$deal, [], $locale) : null,
            self::objects($filters['types'] ?? [], $locale),
            self::rooms($filters['rooms_min'] ?? null, $filters['rooms_max'] ?? null, $locale),
            $city === '' ? null : CityNames::name($city, $cityData->name ?? $city, $locale),
            self::districts($filters['districts'] ?? [], $cityData, $locale),
            self::budget($filters['price_max'] ?? null, $deal, $locale),
        ];

        return implode(' · ', array_filter($parts, fn (?string $part): bool => $part !== null && $part !== ''));
    }

    private static function objects(mixed $types, string $locale): ?string
    {
        $labels = [];

        foreach (is_array($types) ? $types : [] as $type) {
            $key = 'wizard.context.object.'.(self::OBJECTS[$type] ?? '');

            if (is_string($type) && isset(self::OBJECTS[$type]) && BotText::has($key, $locale)) {
                $labels[] = BotText::plain($key, [], $locale);
            }
        }

        return $labels === [] ? null : implode(', ', $labels);
    }

    private static function rooms(mixed $min, mixed $max, string $locale): ?string
    {
        $min = is_int($min) ? $min : null;
        $max = is_int($max) ? $max : null;
        $rooms = match (true) {
            $min !== null && $max !== null => $min === $max ? (string) $min : $min.'–'.$max,
            $min !== null => $min.'+',
            $max !== null => '1–'.$max,
            default => null,
        };

        return $rooms === null ? null : BotText::plain('wizard.context.rooms', ['rooms' => $rooms], $locale);
    }

    private static function districts(mixed $codes, ?CityData $city, string $locale): ?string
    {
        $codes = array_values(array_filter(is_array($codes) ? $codes : [], is_string(...)));

        if ($codes === []) {
            return null;
        }

        $name = $codes[0];

        foreach ($city->districts ?? [] as $district) {
            if ($district->code === $codes[0]) {
                $name = $district->name;
            }
        }

        return count($codes) === 1 ? $name : $name.' '.BotText::plain('radar.title.more', ['n' => (string) (count($codes) - 1)], $locale);
    }

    private static function budget(mixed $max, string $deal, string $locale): ?string
    {
        return is_int($max) && $max > 0 && isset(self::BUDGETS[$deal])
            ? BotText::plain('radar.title.'.self::BUDGETS[$deal], ['price' => BotFormat::money($max, $locale)], $locale)
            : null;
    }

    private static function reference(string $locale, bool $noWait = false): ?ReferenceData
    {
        $context = SourceContext::system($locale, $noWait);

        try {
            return app(SourceManager::class)->reference('source.reference', $context)->source->reference($context);
        } catch (SourceUnavailable) {
            return null;
        }
    }
}
