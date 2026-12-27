<?php

use App\Exceptions\Sources\SourceUnavailable;
use App\Models\User;
use App\Services\Sources\SourceContext;
use App\Services\Sources\Stub\StubReferenceSource;
use App\Services\Telegram\WizardReference;
use App\Telegram\Keyboards\AreaKeyboard;
use Tests\Support\Bot\WizardReferenceFixture;

/*
 * WP-54 step 2: `WizardReference`, the wizard's one adapter over the reference source (cities, districts, zones) and
 * the city statistics (presets, typical prices), and the radar limit of HOMI's configuration. Over the stub driver,
 * and over the six-city fixture of the wizard's tests; a source that is down throws `SourceUnavailable` unchanged.
 */

function wizardReference(string $locale = 'ru'): WizardReference
{
    return WizardReference::for(new SourceContext($locale, 'USD', User::factory()->create()));
}

it('lists the stub driver\'s cities and finds one by code', function (): void {
    $reference = wizardReference();

    expect(array_map(static fn ($city): string => $city->code, $reference->cities()))->toBe(['tashkent', 'tashkent_region', 'andijan'])
        ->and($reference->city('tashkent')?->name)->toBe('Ташкент')
        ->and($reference->city('tashkent')?->hasMetro)->toBeTrue()
        ->and($reference->city('nowhere'))->toBeNull();
});

it('gives the districts and the zones of a city in the reference order, none for an unknown city', function (): void {
    $reference = wizardReference('en');

    expect(count($reference->districts('tashkent')))->toBe(12)
        ->and($reference->districts('tashkent')[0]->code)->toBe('bektemir')
        ->and(array_map(static fn ($zone): string => $zone->code, $reference->zones('tashkent')))->toBe(['center', 'near_center'])
        ->and($reference->zones('andijan'))->toBe([])
        ->and($reference->districts('nowhere'))->toBe([]);
});

it('gives city presets and typical prices, with common presets as the fallback', function (): void {
    $reference = wizardReference();

    expect($reference->presets('tashkent', 'rent_long'))->toBe([300, 400, 500, 600, 800, 1000, 1500])
        ->and($reference->presets('tashkent', 'sale'))->toBe([40000, 60000, 80000, 100000, 150000, 200000])
        ->and($reference->presets('andijan', 'rent_long'))->toBe([200, 300, 350, 500])
        ->and($reference->presets('andijan', 'sale'))->toBe([40000, 60000, 80000, 100000, 150000, 200000])
        ->and($reference->presets('nowhere', 'rent_daily'))->toBe([30, 50, 80, 120])
        ->and($reference->typicalPrice('tashkent', 'rent_long'))->toBe(700)
        ->and($reference->typicalPrice('tashkent', 'rent_daily'))->toBeNull()
        ->and($reference->typicalPrice('andijan', 'sale'))->toBeNull();
});

it('offers «Не дороже рынка» for a city with a median and the deals rent_long and sale only (BR-BOT-032)', function (): void {
    $reference = wizardReference();

    expect($reference->belowMedianAvailable('tashkent', 'rent_long', ['apartment']))->toBeTrue()
        ->and($reference->belowMedianAvailable('tashkent', 'sale', ['land']))->toBeTrue()
        ->and($reference->belowMedianAvailable('tashkent', 'rent_daily', ['apartment']))->toBeFalse()
        ->and($reference->belowMedianAvailable('tashkent_region', 'rent_long', ['house']))->toBeTrue()
        ->and($reference->belowMedianAvailable('andijan', 'rent_long', ['apartment']))->toBeFalse();
});

it('narrows «Не дороже рынка» to flats with bot.dev052 on', function (): void {
    config(['bot.dev052' => true]);
    $reference = wizardReference();

    expect($reference->belowMedianAvailable('tashkent', 'rent_long', ['apartment']))->toBeTrue()
        ->and($reference->belowMedianAvailable('tashkent', 'rent_long', ['apartment', 'house']))->toBeFalse();
})->todo('DEV-052 is not approved');

it('reads the radar limit from HOMI\'s configuration, not from the source', function (): void {
    config(['radar.max' => 7]);

    expect(wizardReference()->radarLimit())->toBe(7);
});

it('asks the source once per adapter for each kind of data', function (): void {
    $fixture = WizardReferenceFixture::bind();
    $reference = wizardReference();

    $reference->cities();
    $reference->districts('tashkent');
    $reference->presets('tashkent', 'rent_long');
    $reference->typicalPrice('tashkent', 'sale');

    expect($fixture->calls)->toBe(['reference', 'cities']);
});

it('has the legacy number of districts per city in the wizard\'s six-city fixture (BR-BOT-026)', function (): void {
    WizardReferenceFixture::bind();
    $reference = wizardReference();
    $counts = [];

    foreach ($reference->cities() as $city) {
        $counts[$city->code] = count($reference->districts($city->code));
    }

    expect($counts)->toBe(['tashkent' => 12, 'tashkent_region' => 22, 'andijan' => 15, 'namangan' => 13, 'kokand' => 0, 'fergana' => 17]);
});

it('keeps the stub fixture consistent: the same cities in reference and cities, and the district buttons the area keyboard shows', function (): void {
    $reference = wizardReference();
    $codes = array_map(static fn ($city): string => $city->code, $reference->cities());
    $stats = array_map(static fn ($city): string => $city->code, app(StubReferenceSource::class)->cities(new SourceContext('ru', 'USD', null)));

    expect($stats)->toEqualCanonicalizing($codes)
        ->and($codes)->toBe(['tashkent', 'tashkent_region', 'andijan']);

    foreach ($reference->cities() as $city) {
        $districts = AreaKeyboard::sorted($reference->districts($city->code), 'ru');
        $keyboard = AreaKeyboard::for($reference->cities(), $city, $districts, [], [], false, 'ru', static fn (string $op, ?string $value): string => 'k1:wz:abc123:'.$op.($value === null ? '' : ':'.$value));
        $buttons = array_filter(array_merge(...$keyboard->toArray()['inline_keyboard']), static fn (array $button): bool => str_starts_with($button['callback_data'], 'k1:wz:abc123:ds:'));

        expect(count($buttons))->toBe(count($city->districts), $city->code)
            ->and(count($districts))->toBe(['tashkent' => 12, 'tashkent_region' => 5, 'andijan' => 0][$city->code], $city->code);
    }
});

it('throws SourceUnavailable unchanged when the source is down', function (string $method, array $args): void {
    WizardReferenceFixture::bind()->down = true;

    expect(fn () => wizardReference()->{$method}(...$args))->toThrow(SourceUnavailable::class);
})->with([
    'cities' => ['cities', []],
    'city' => ['city', ['tashkent']],
    'districts' => ['districts', ['tashkent']],
    'zones' => ['zones', ['tashkent']],
    'presets' => ['presets', ['tashkent', 'rent_long']],
    'typicalPrice' => ['typicalPrice', ['tashkent', 'rent_long']],
    'belowMedianAvailable' => ['belowMedianAvailable', ['tashkent', 'rent_long', ['apartment']]],
]);
