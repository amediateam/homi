<?php

use App\Exceptions\Sources\LegacyContractError;
use App\Services\Parsing\PiiMasker;
use App\Services\Sources\Legacy\Translators\LandingPinsTranslator;
use Illuminate\Support\Facades\Config;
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

it('treats an unreadable nonempty string as contact data', function (): void {
    $limit = ini_set('pcre.backtrack_limit', '1');

    try {
        $text = 'Call +998 90 123 45 67';
        $masked = PiiMasker::mask($text);

        expect($masked->text)->toBe('')
            ->and($masked->placeholders)->toBe([])
            ->and(PiiMasker::containsContact($text))->toBeTrue()
            ->and(PiiMasker::containsContact(''))->toBeFalse();
    } finally {
        ini_set('pcre.backtrack_limit', $limit);
    }
});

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
        ->and($rent->pins[4]->tone)->toBeNull();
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

it('drops phone-like text in points and fallback district names', function (): void {
    $pins = LandingPinsTranslator::translate(landingPinFixture('pins-rent.phone'), 'rent', $this->generatedAt);

    expect(array_column($pins->pins, 'number'))->toBe([920003]);
});

it('checks a fallback name even if the current locale can replace it', function (): void {
    $fixture = landingPinFixture('pins-rent.phone');
    $pins = LandingPinsTranslator::translate($fixture, 'rent', $this->generatedAt, ['fixture_unknown' => 'Localized']);

    expect(array_column($pins->pins, 'number'))->toBe([920003]);
});

it('caps pins and medians after dropping ignored entries', function (string $key, int $cap): void {
    $fixture = $key === 'pins' ? landingPinFixture('pins-rent') : landingPinFixture('pins-rent.point_medians');
    $valid = $fixture[$key][0];
    $ignored = $key === 'pins' ? array_replace($valid, ['x' => 101]) : array_replace($valid, ['district_code' => 'pt:fixture']);
    $fixture[$key] = [...array_fill(0, $cap, $valid), $ignored];

    expect(LandingPinsTranslator::translate($fixture, 'rent', $this->generatedAt)->{$key})->toHaveCount($cap);

    $fixture[$key][] = $valid;
    expect(fn () => LandingPinsTranslator::translate($fixture, 'rent', $this->generatedAt))
        ->toThrow(LegacyContractError::class);
})->with([['pins', 2000], ['medians', 500]]);

it('retains realistic multilingual points and fallback names', function (string $address): void {
    $pin = landingPinFixture('pins-rent')['pins'][0];
    $pin['point'] = " \t\u{202A}{$address}\u{202E}\n ";
    $pin['district'] = " \u{0001}\u{2066}{$address}\u{2069} ";
    $fixture = ['pins' => [$pin], 'bargains_week' => null, 'medians' => []];

    $translated = LandingPinsTranslator::translate($fixture, 'rent', $this->generatedAt)->pins;

    expect($translated)->toHaveCount(1)
        ->and($translated[0]->point)->toBe($address)
        ->and($translated[0]->district->name)->toBe($address);
})->with(['ул. Навои, 12', 'Chilonzor 9-kvartal', 'Юнусобод 4-мавзе', 'м. Буюк Ипак Йули', "Mirzo Ulug'bek tumani", 'ТЦ Самарканд Дарвоза']);

it('applies the point and district limits after cleaning and replaces an empty point with null', function (): void {
    $pin = landingPinFixture('pins-rent')['pins'][0];
    $fixture = ['pins' => [
        array_replace($pin, ['id' => 1, 'point' => "\u{202A}".str_repeat('ў', 120)."\n", 'district' => str_repeat('ў', 64)." \u{2069}"]),
        array_replace($pin, ['id' => 2, 'point' => str_repeat('ў', 121)]),
        array_replace($pin, ['id' => 3, 'district' => str_repeat('ў', 65)]),
        array_replace($pin, ['id' => 4, 'point' => " \t\u{2066}\u{202B} "]),
    ], 'bargains_week' => null, 'medians' => []];

    $pins = LandingPinsTranslator::translate($fixture, 'rent', $this->generatedAt)->pins;

    expect(array_column($pins, 'number'))->toBe([1, 4])
        ->and($pins[0]->point)->toBe(str_repeat('ў', 120))
        ->and($pins[0]->district->name)->toBe(str_repeat('ў', 64))
        ->and($pins[1]->point)->toBeNull();
});

it('drops a pin whose y coordinate is outside the map', function (float $y): void {
    $fixture = landingPinFixture('pins-rent');
    $fixture['pins'][0]['y'] = $y;

    expect(array_column(LandingPinsTranslator::translate($fixture, 'rent', $this->generatedAt)->pins, 'number'))
        ->not->toContain(920001)
        ->toContain(920002);
})->with(['above the map' => [100.1], 'below zero' => [-0.1]]);
