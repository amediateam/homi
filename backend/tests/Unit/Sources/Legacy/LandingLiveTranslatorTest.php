<?php

use App\Exceptions\Sources\LegacyContractError;
use App\Services\Sources\Legacy\LegacyLandingFiles;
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
        ->and(array_map(get_object_vars(...), $live->showcaseSale))->toBe([['districtCode' => 'chilanzar', 'count' => 12]]);

});

it('formats now as DATE_ATOM without the upstream fraction', function (): void {
    $this->live['now'] = '2026-12-14T15:00:00.1234567890123456789+0500';

    expect(LandingLiveTranslator::translate($this->live, $this->generatedAt)->now)
        ->toBe('2026-12-14T15:00:00+05:00');
});

it('formats seen_at as DATE_ATOM without the upstream fraction', function (): void {
    $this->live['latest'][0]['seen_at'] = '2026-12-14T10:00:00.1234567890123456789Z';

    expect(LandingLiveTranslator::translate($this->live, $this->generatedAt)->latest[0]->seenAt)
        ->toBe('2026-12-14T10:00:00+00:00');
});

it('drops district codes with a run of seven or more digits', function (): void {
    $this->live['latest'][0]['district_code'] = 'block-1234567';
    $this->live['latest'][1]['district_code'] = '123456789';
    $this->live['latest'][2]['district_code'] = 'block-123456';
    $this->live['showcase']['rent']['districts'] = ['block-1234567' => 4, '123456789' => 5, 'block-123456' => 6];

    $live = LandingLiveTranslator::translate($this->live, $this->generatedAt);

    expect(array_column($live->latest, 'number'))->toBe(range(920003, 920006))
        ->and($live->latest[0]->district->code)->toBe('block_123456')
        ->and(array_column($live->showcaseRent, 'districtCode'))->toBe(['block_123456']);
});

it('keeps all valid latest rows in order with realistic timestamps and integer prices', function (): void {
    $last = $this->live['latest'][5];
    $last['id'] = 920099;
    $this->live['latest'][] = $last;

    $live = LandingLiveTranslator::translate($this->live, $this->generatedAt);

    expect(array_column($live->latest, 'number'))->toBe([...range(920001, 920006), 920099])
        ->and(array_column($live->latest, 'priceUsd'))->toBe([450, 565, 680, 795, 910, 1025, 1025]);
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

it('caps latest and each showcase deal after dropping ignored entries', function (string $key, int $cap): void {
    if ($key === 'latest') {
        $this->live['latest'] = [...array_fill(0, $cap, $this->live['latest'][0]), ['seen_at' => 'invalid']];
        $add = function (): void {
            $this->live['latest'][] = $this->live['latest'][0];
        };
    } else {
        $deal = substr($key, strlen('showcase.'));
        $this->live['showcase'][$deal]['districts'] = ['ignored' => 0];

        for ($i = 0; $i < $cap; $i++) {
            $this->live['showcase'][$deal]['districts']["district_{$i}"] = 1;
        }

        $add = function () use ($deal): void {
            $this->live['showcase'][$deal]['districts']['one_more'] = 1;
        };
    }

    expect(LandingLiveTranslator::translate($this->live, $this->generatedAt))->not->toBeNull();
    $add();
    expect(fn () => LandingLiveTranslator::translate($this->live, $this->generatedAt))->toThrow(LegacyContractError::class);
})->with([['latest', 200], ['showcase.rent', 300], ['showcase.sale', 300]]);

it('treats unusable showcase districts as an empty deal', function (mixed $rent): void {
    $this->live['showcase']['rent'] = $rent;

    expect(LandingLiveTranslator::translate($this->live, $this->generatedAt)->showcaseRent)->toBe([]);
})->with([['unusable'], [[]], [['districts' => false]], [['districts' => ['chilanzar' => 0]]]]);

it('merges canonical showcase district codes in their first occurrence order', function (): void {
    $this->live['showcase']['rent']['districts']['mirzo_ulugbek'] = 3;

    expect(array_map(get_object_vars(...), LandingLiveTranslator::translate($this->live, $this->generatedAt)->showcaseRent))->toBe([
        ['districtCode' => 'mirzo_ulugbek', 'count' => 28],
        ['districtCode' => 'fixture_unknown', 'count' => 4],
    ]);
});

it('drops contact data in a latest fallback district name', function (string $contact): void {
    $this->live['latest'][2]['district'] = $contact;

    expect(array_column(LandingLiveTranslator::translate($this->live, $this->generatedAt)->latest, 'number'))
        ->toBe([920001, 920002, 920004, 920005, 920006]);
})->with([
    'link' => ['https://example.test/contact'],
    'handle' => ['＠fixture_agent'],
    'controls inside a handle' => ["@fi\u{0000}xture"],
    'email' => ['fixture@example.test'],
    'phone' => ['+998 90 123 45 67'],
    'card' => ['4111-1111-1111-1111'],
    'digit run' => ['1234567'],
]);

it('keeps a latest item with a null district code and exposes no district', function (): void {
    $this->live['latest'][0]['district_code'] = null;

    $first = LandingLiveTranslator::translate($this->live, $this->generatedAt)->latest[0];

    expect($first->number)->toBe(920001)->and($first->district)->toBeNull();
});

it('derives the refresh lock duration from two HTTP attempts and five seconds', function (): void {
    config(['legacy.landing.timeout' => 8, 'legacy.connect_timeout' => 4]);
    expect(LegacyLandingFiles::refreshSeconds())->toBe(29);

    config(['legacy.landing.timeout' => 3, 'legacy.connect_timeout' => 2]);
    expect(LegacyLandingFiles::refreshSeconds())->toBe(15);
});
