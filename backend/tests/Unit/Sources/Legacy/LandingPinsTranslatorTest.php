<?php

use App\Services\Sources\Legacy\Translators\LandingPinsTranslator;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    Config::set(['brand.bot_username' => 'homi_fixture_bot', 'legacy.landing.media_public_url' => 'https://media.example/ls/']);
    $this->generatedAt = '2026-12-14T10:00:00+00:00';
});

function landingPinFixture(string $name): array
{
    return json_decode(file_get_contents(resource_path("fixtures/legacy/landing/{$name}.json")), true, flags: JSON_THROW_ON_ERROR);
}

it('maps rent pins and keeps nullable floor fields and districts', function (): void {
    $rent = LandingPinsTranslator::translate(landingPinFixture('pins-rent'), 'rent', $this->generatedAt);
    [$first, $second, $third, $fourth] = $rent->pins;

    expect($rent->generatedAt)->toBe($this->generatedAt)
        ->and($rent->bargainsWeek)->toBe(125)
        ->and($rent->pins)->toHaveCount(19)
        ->and(array_column($rent->pins, 'number'))->not->toContain(920020)
        ->and([$first->number, $first->x, $first->y, $first->rooms, $first->priceUsd, $first->deltaPct, $first->tone, $first->area])
        ->toBe([920001, 18.5, 81.75, 1, 450, -17, 'good', 37.5])
        ->and([$first->ageMin, $first->inAll, $first->inRooms])->toBe([17, true, true])
        ->and([$first->floor, $first->floorsTotal, $second->floor, $second->floorsTotal])->toBe([null, 7, 1, null])
        ->and([$first->isOwner, $second->isOwner, $third->isOwner])->toBe([true, false, null])
        ->and($third->district)->toBeNull()
        ->and($third->point)->toBe('Тестовый ориентир 3')
        ->and($first->district->code)->toBe('mirzo_ulugbek')
        ->and($first->link)->toBe('https://t.me/homi_fixture_bot?startapp=l_920001-web')
        ->and($first->photoUrl)->toBe('https://media.example/ls/fixture-rent_1.webp')
        ->and($fourth->photoUrl)->toBeNull()
        ->and($rent->pins[4]->tone)->toBeNull()
        ->and(json_encode($rent))->not->toContain('dots', 'LegacyLandingFixtureBot');
});

it('keeps district medians and omits point medians', function (): void {
    $rent = LandingPinsTranslator::translate(landingPinFixture('pins-rent.point_medians'), 'rent', $this->generatedAt);
    expect(array_map(get_object_vars(...), $rent->medians))->toBe([
        ['districtCode' => 'mirzo_ulugbek', 'rooms' => 1, 'medianUsd' => 544, 'n' => 20],
    ]);
});

it('omits sale bargains, sale medians and photos without a media prefix', function (): void {
    Config::set('legacy.landing.media_public_url', '');
    $sale = landingPinFixture('pins-sale');
    $sale['bargains_week'] = 7;
    $sale['medians'] = landingPinFixture('pins-rent.point_medians')['medians'];

    $pins = LandingPinsTranslator::translate($sale, 'sale', $this->generatedAt);
    expect($pins->bargainsWeek)->toBeNull()
        ->and($pins->medians)->toBe([])
        ->and(array_filter(array_column($pins->pins, 'photoUrl')))->toBe([])
        ->and($pins->pins[5]->tone)->toBe('no_repair');
});

it('drops phone-like text in points and fallback district names with one safe warning', function (): void {
    Log::shouldReceive('warning')->once()->with('landing.phone_in_item', ['file' => 'pins-rent.json', 'item' => 0]);
    $pins = LandingPinsTranslator::translate(landingPinFixture('pins-rent.phone'), 'rent', $this->generatedAt);

    expect(array_column($pins->pins, 'number'))->toBe([920003]);
});

it('checks the legacy district name only when it is kept', function (): void {
    $fixture = landingPinFixture('pins-rent.phone');
    $pins = LandingPinsTranslator::translate($fixture, 'rent', $this->generatedAt, ['fixture_unknown' => 'Localized']);

    expect(array_column($pins->pins, 'number'))->toBe([920002, 920003])
        ->and($pins->pins[0]->district->name)->toBe('Localized');
});
