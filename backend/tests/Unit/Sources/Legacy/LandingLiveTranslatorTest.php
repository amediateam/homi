<?php

use App\Exceptions\Sources\LegacyContractError;
use App\Services\Parsing\PiiMasker;
use App\Services\Sources\Legacy\Translators\LandingLiveTranslator;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    Config::set('brand.bot_username', 'homi_fixture_bot');
    $this->live = json_decode(file_get_contents(resource_path('fixtures/legacy/landing/live.json')), true, flags: JSON_THROW_ON_ERROR);
    $this->generatedAt = '2026-12-14T10:00:00+00:00';
});

it('maps the live fixture including the sheet and positive showcase district counts', function (): void {
    $live = LandingLiveTranslator::translate($this->live, $this->generatedAt, ['mirzo_ulugbek' => 'Mirzo Ulugbek']);
    $first = $live->latest[0];

    expect([$live->now, $live->generatedAt, $live->day, $live->week])
        ->toBe(['2026-12-14T15:00:00+05:00', $this->generatedAt, 154, 609])
        ->and([$live->allCount, $live->allPerDay, $live->demoCount, $live->demoPerDay])->toBe([361, 51.5, 82, 11.7])
        ->and([$first->number, $first->rooms, $first->priceUsd, $first->deltaPct, $first->tone, $first->area])
        ->toBe([920001, 1, 450, -19, 'good', null])
        ->and([$first->district->code, $first->district->name])->toBe(['mirzo_ulugbek', 'Mirzo Ulugbek'])
        ->and($first->seenAt)->toBe('2026-12-14T14:58:30+05:00')
        ->and($first->link)->toBe('https://t.me/homi_fixture_bot?startapp=l_920001-web')
        ->and($live->latest[4]->tone)->toBeNull()
        ->and($live->latest[5]->tone)->toBe('no_repair')
        ->and(array_map(get_object_vars(...), $live->showcaseRent))->toBe([
            ['districtCode' => 'mirzo_ulugbek', 'count' => 25],
            ['districtCode' => 'fixture_unknown', 'count' => 4],
        ])
        ->and(array_map(get_object_vars(...), $live->showcaseSale))->toBe([['districtCode' => 'chilanzar', 'count' => 12]])
        ->and(json_encode($live))->not->toContain('since', 'LegacyLandingFixtureBot', 'total', 'owners');

    foreach ($live->latest as $item) {
        expect(PiiMasker::containsPhone($item->district->name))->toBeFalse();
    }
});

it('keeps realistic ISO timestamps and integer prices and limits latest to six in order', function (): void {
    $last = $this->live['latest'][5];
    $last['id'] = 920099;
    $this->live['latest'][] = $last;

    $live = LandingLiveTranslator::translate($this->live, $this->generatedAt);

    expect(array_column($live->latest, 'number'))->toBe(range(920001, 920006))
        ->and(array_column($live->latest, 'priceUsd'))->toBe([450, 565, 680, 795, 910, 1025]);
});

it('clamps counts and fills missing showcase deals with empty lists', function (): void {
    $this->live['day'] = 1000;
    $this->live['sheet']['demo']['count'] = 1000;
    unset($this->live['showcase']['sale']);

    $live = LandingLiveTranslator::translate($this->live, $this->generatedAt);
    expect($live->day)->toBe(609)
        ->and($live->demoCount)->toBe(361)
        ->and($live->showcaseRent)->toHaveCount(2)
        ->and($live->showcaseSale)->toBe([]);

    unset($this->live['showcase']);
    $live = LandingLiveTranslator::translate($this->live, $this->generatedAt);
    expect($live->showcaseRent)->toBe([])->and($live->showcaseSale)->toBe([]);
});

it('rejects a missing latest key and an invalid now', function (): void {
    $missing = json_decode(file_get_contents(resource_path('fixtures/legacy/landing/live.missing_key.json')), true, flags: JSON_THROW_ON_ERROR);
    foreach ([[$missing, 'latest'], [array_replace($this->live, ['now' => '2026-02-30T15:00:00+05:00']), 'now']] as [$data, $key]) {
        try {
            LandingLiveTranslator::translate($data, $this->generatedAt);
            test()->fail('Expected a contract error.');
        } catch (LegacyContractError $error) {
            expect($error->keys)->toBe([$key]);
        }
    }
});

it('drops individual listings with invalid timestamps or district codes', function (): void {
    $this->live['latest'][0]['seen_at'] = 'next Monday';
    $this->live['latest'][1]['district_code'] = "chilanzar\n";

    expect(array_column(LandingLiveTranslator::translate($this->live, $this->generatedAt)->latest, 'number'))
        ->toBe([920003, 920004, 920005, 920006]);
});
