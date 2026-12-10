<?php

use App\Models\Radar;
use App\Models\User;
use App\Services\Search\SearchFilters;
use App\Telegram\Rendering\RadarTitle;
use Database\Factories\RadarFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
 * WP-55 step 2, unit test 1: the radar title of `/subs`, the card and the delete confirmation (TXT-BOT-059,
 * BR-BOT-065) — `<сделка> · <объект> · <комнаты> · <город> · <первый район> +N · <бюджет>`, a part left open left
 * out — over the stub reference (`source.reference`), and its button form, cut to 60 characters with `…`.
 */

uses(TestCase::class, RefreshDatabase::class);

/** @param  array<string, mixed>  $filters */
function titleOf(array $filters, string $locale = 'ru'): string
{
    return RadarTitle::for(SearchFilters::fromNormalised([...RadarFactory::DEFAULT_FILTERS, ...$filters]), $locale);
}

it('words the full title as the legacy sample', function (): void {
    expect(titleOf(['types' => ['apartment'], 'rooms_min' => 2, 'rooms_max' => 2, 'districts' => ['yunusobod', 'chilonzor'], 'price_max' => 800]))
        ->toBe('Аренда · квартира · 2 комн. · Ташкент · Юнусабад +1 · до $800/мес');
});

it('leaves the districts out when the radar takes the whole city', function (): void {
    expect(titleOf(['types' => ['apartment'], 'rooms_min' => 2, 'rooms_max' => 2, 'price_max' => 800]))
        ->toBe('Аренда · квартира · 2 комн. · Ташкент · до $800/мес');
});

it('names one district without a count, and counts the others after the first', function (): void {
    expect(titleOf(['districts' => ['yunusobod']]))->toBe('Аренда · квартира · Ташкент · Юнусабад')
        ->and(titleOf(['districts' => ['yunusobod', 'chilonzor', 'mirzo_ulugbek']]))->toBe('Аренда · квартира · Ташкент · Юнусабад +2');
});

it('leaves out every part that is "any"', function (): void {
    expect(titleOf(['types' => ['apartment'], 'rooms_min' => null, 'rooms_max' => null, 'price_max' => null]))->toBe('Аренда · квартира · Ташкент')
        ->and(titleOf(['deal' => 'sale', 'types' => ['land'], 'price_max' => 50000]))->toBe('Покупка · участок · Ташкент · до $50 000')
        ->and(titleOf(['deal' => 'rent_daily', 'types' => ['room'], 'price_max' => 40]))->toBe('Посуточно · комната · Ташкент · до $40/сутки');
});

it('words the title in uz and en', function (): void {
    $filters = ['types' => ['apartment'], 'rooms_min' => 2, 'rooms_max' => 3, 'districts' => ['yunusobod', 'chilonzor'], 'price_max' => 800];

    expect(titleOf($filters, 'uz'))->toBe('Ijara · kvartira · 2–3 xonali · Toshkent · Yunusobod +1 · $800/oy gacha')
        ->and(titleOf($filters, 'en'))->toBe('Rent · flat · 2–3 rooms · Tashkent · Yunusabad +1 · up to $800/month');
});

it('gives the same title for a stored radar as for its filters', function (): void {
    $radar = Radar::factory()->for(User::factory())->filters(['districts' => ['yunusobod', 'chilonzor'], 'price_max' => 800])->create();

    expect(RadarTitle::of($radar, 'ru'))->toBe(RadarTitle::for($radar->searchFilters(), 'ru'))
        ->and(RadarTitle::many([$radar], 'en'))->toBe([$radar->id => RadarTitle::for($radar->searchFilters(), 'en')]);
});

it('cuts a button title to 60 characters with an ellipsis, and leaves a shorter one as it is', function (): void {
    $long = str_repeat('Юнусабад · ', 8);

    expect(RadarTitle::button('Аренда · квартира'))->toBe('Аренда · квартира')
        ->and(RadarTitle::button(mb_substr($long, 0, 60)))->toBe(mb_substr($long, 0, 60))
        ->and(RadarTitle::button($long))->toBe(mb_substr($long, 0, 59).'…')
        ->and(mb_strlen(RadarTitle::button($long)))->toBe(60);
});
