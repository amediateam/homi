<?php

namespace App\Telegram\Rendering;

use App\Enums\Deal;
use App\Enums\Tenant;
use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Search\SearchFilters;
use App\Services\Telegram\WizardReference;

/**
 * The summary rows of a radar's conditions (WP-54, `04` §3.7, BR-BOT-039), for the wizard's review, the saved message
 * and WP-55's radar card: `🏠` deal, object and rooms; `📍` the city and its districts, zones and metro, or `<Город>
 * целиком` (DEC-54); `💰` the budget by deal; `👤` the owner filter; `👥` the tenant and the pets row, both left out for
 * "any". A last line `summary.extra_filters` says the filters hold conditions the wizard cannot show (a radar made in
 * the Mini App, Q-BOT-026). Names of the reference are escaped; a district the reference no longer has shows its code.
 *
 * `$tenant` is the wizard's own answer (DEC-128): the normaliser keeps the tenant for a long rent only until WP-64, so
 * the wizard passes the answer it keeps for a daily rent; without it the filters' tenant is shown.
 */
final class RadarSummaryRenderer
{
    /**
     * @return list<string> catalogue HTML, one row each
     *
     * @throws SourceUnavailable
     */
    public static function rows(SearchFilters $filters, string $locale, WizardReference $reference, ?Tenant $tenant = null): array
    {
        $tenant ??= $filters->tenant;
        $rows = [self::home($filters, $locale), self::place($filters, $locale, $reference), self::budget($filters, $locale)];
        $rows[] = BotText::get('summary.owner.'.$filters->owner->value, [], $locale);

        if ($tenant !== null) {
            $rows[] = BotText::get('summary.tenant.'.$tenant->value, [], $locale);
        }

        if ($filters->petsOnly || $filters->pets) {
            $rows[] = BotText::get($filters->petsOnly ? 'summary.pets.allowed' : 'summary.pets.not_forbidden', [], $locale);
        }

        if (self::hasExtra($filters)) {
            $rows[] = BotText::get('summary.extra_filters', [], $locale);
        }

        return $rows;
    }

    /** Whether the filters hold a condition the wizard has no step for. */
    public static function hasExtra(SearchFilters $filters): bool
    {
        return $filters->priceMin !== null || $filters->furnished !== null || $filters->renovation !== []
            || $filters->floorNotFirst || $filters->floorNotLast || $filters->areaMin !== null || $filters->areaMax !== null
            || $filters->market !== null || $filters->appliances !== [] || $filters->polygon !== null;
    }

    private static function home(SearchFilters $filters, string $locale): string
    {
        $params = [
            'deal' => Html::raw(BotText::get('wizard.context.deal.'.$filters->deal->value, [], $locale)),
            'object' => Html::raw(WizardFrame::objects($filters->types, $locale)),
        ];
        $rooms = WizardFrame::rooms($filters->roomsMin, $filters->roomsMax);

        return $rooms === null
            ? BotText::get('summary.home', $params, $locale)
            : BotText::get('summary.home_rooms', [...$params, 'rooms' => Html::raw(BotText::get('wizard.context.rooms', ['rooms' => $rooms], $locale))], $locale);
    }

    /** @throws SourceUnavailable */
    private static function place(SearchFilters $filters, string $locale, WizardReference $reference): string
    {
        $city = $reference->city($filters->city);
        $name = CityNames::name($filters->city, $city->name ?? $filters->city, $locale);
        $districts = [];

        foreach ($city->districts ?? [] as $district) {
            $districts[$district->code] = $district->name;
        }

        $zones = [];

        foreach ($city->zones ?? [] as $zone) {
            $zones[$zone->code] = $zone->name;
        }

        $parts = [
            ...array_map(static fn (string $code): string => $districts[$code] ?? $code, $filters->districts),
            ...array_map(static fn (string $code): string => $zones[$code] ?? $code, $filters->zones),
            ...($filters->nearMetro ? [BotText::plain('summary.near_metro', [], $locale)] : []),
        ];

        return $parts === []
            ? BotText::get('summary.place_whole', ['city' => $name], $locale)
            : BotText::get('summary.place', ['city' => $name, 'districts' => implode(', ', $parts)], $locale);
    }

    private static function budget(SearchFilters $filters, string $locale): string
    {
        if ($filters->priceMax === null) {
            return BotText::get($filters->belowMedian ? 'summary.budget.any_below_market' : 'summary.budget.any', [], $locale);
        }

        $key = match ($filters->deal) {
            Deal::RentLong => $filters->belowMedian ? 'month_below_market' : 'month',
            Deal::RentDaily => 'day',
            Deal::Sale => $filters->belowMedian ? 'total_below_market' : 'total',
        };

        return BotText::get('summary.budget.'.$key, ['price' => BotFormat::money($filters->priceMax, $locale)], $locale);
    }
}
