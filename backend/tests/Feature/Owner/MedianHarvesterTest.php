<?php

use App\Events\Listings\LegacyCardFetched;
use App\Models\HarvestedMedian;
use App\Models\User;
use App\Services\Owner\MedianBook;
use App\Services\Sources\Data\MarketComparison;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Tests\Support\LegacyFixtures;
use Tests\Support\LegacyListingsHttp;

/*
 * WP-84 part B, "Harvested medians and demand": `LegacyCardFetched` on a legacy card's cache miss, `HarvestMedian`
 * keeping a district or city median (fresh, with `n`, by rooms, never per m²) and never replacing a newer one, and
 * `MedianBook` with its city fallback.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-04 09:00:00');
});

/** @param  array<string, mixed>  $overrides  of the comparison */
function harvestComparison(array $overrides = [], ?string $district = 'yunusobod', ?int $rooms = 2, ?string $deal = 'rent_long'): void
{
    $comparison = MarketComparison::fromArray([
        'value' => 672, 'own' => 600, 'n' => 14, 'metric' => 'month', 'scope' => 'district', 'rooms' => 2,
        'near_class' => null, 'radius_km' => null, 'district' => 'Юнусабад', 'place_value' => null, 'note' => null,
        'updated' => '2026-11-12', 'has_reason' => false, 'price_usd' => 600, 'price_per_m2' => null, ...$overrides,
    ]);

    LegacyCardFetched::dispatch(100001, $district, $rooms, $deal, $comparison);
}

/** @return array<string, mixed>|null */
function harvestedRow(string $district = 'yunusobod', int $rooms = 2): ?array
{
    $median = HarvestedMedian::query()->where('city', 'tashkent')->where('district_code', $district)->where('rooms', $rooms)->first();

    return $median === null ? null : [
        'value_usd' => $median->value_usd, 'n' => $median->n, 'updated' => $median->updated->toDateString(), 'deal' => $median->deal,
    ];
}

it('keeps a district comparison under the city of its district', function (): void {
    harvestComparison();

    expect(HarvestedMedian::query()->count())->toBe(1)
        ->and(harvestedRow())->toBe(['value_usd' => 672, 'n' => 14, 'updated' => '2026-11-12', 'deal' => 'rent_long']);
});

it('keeps a city comparison under the empty district, by the comparison\'s rooms', function (): void {
    harvestComparison(['scope' => 'city', 'rooms' => 3, 'value' => 810.4], rooms: 4);

    expect(harvestedRow('', 3))->toBe(['value_usd' => 810, 'n' => 14, 'updated' => '2026-11-12', 'deal' => 'rent_long'])
        ->and(harvestedRow())->toBeNull();
});

it('skips what is not a fresh median by rooms of a matched district', function (array $overrides, ?string $district, ?int $rooms, ?string $deal): void {
    harvestComparison($overrides, $district, $rooms, $deal);

    expect(HarvestedMedian::query()->count())->toBe(0);
})->with([
    'near' => [['scope' => 'near'], 'yunusobod', 2, 'rent_long'],
    'no scope' => [['scope' => null], 'yunusobod', 2, 'rent_long'],
    'per m²' => [['metric' => 'm2'], 'yunusobod', 2, 'rent_long'],
    'no n' => [['n' => null], 'yunusobod', 2, 'rent_long'],
    'a zero value' => [['value' => 0], 'yunusobod', 2, 'rent_long'],
    '61 days old' => [['updated' => '2026-10-04'], 'yunusobod', 2, 'rent_long'],
    'no date' => [['updated' => null], 'yunusobod', 2, 'rent_long'],
    'not a date' => [['updated' => '2026-13-45'], 'yunusobod', 2, 'rent_long'],
    'in the future' => [['updated' => '2026-12-09'], 'yunusobod', 2, 'rent_long'],
    'no district' => [[], null, 2, 'rent_long'],
    'an unknown district' => [[], 'atlantis', 2, 'rent_long'],
    'no rooms' => [['rooms' => null], 'yunusobod', null, 'rent_long'],
    'no deal' => [[], 'yunusobod', 2, null],
]);

it('keeps a median of exactly 60 days', function (): void {
    harvestComparison(['updated' => '2026-10-05']);

    expect(harvestedRow()['updated'] ?? null)->toBe('2026-10-05');
});

it('never replaces a newer median with an older one; the same or a newer date replaces it', function (): void {
    harvestComparison(['updated' => '2026-11-20', 'value' => 700]);
    harvestComparison(['updated' => '2026-11-12', 'value' => 500]);
    expect(harvestedRow()['value_usd'] ?? null)->toBe(700);

    harvestComparison(['updated' => '2026-11-20', 'value' => 710, 'n' => 20]);
    expect(harvestedRow())->toBe(['value_usd' => 710, 'n' => 20, 'updated' => '2026-11-20', 'deal' => 'rent_long']);

    harvestComparison(['updated' => '2026-12-01', 'value' => 720]);
    expect(harvestedRow()['value_usd'] ?? null)->toBe(720)
        ->and(HarvestedMedian::query()->count())->toBe(1);
});

it('compares the dates of a row the model wrote: the same date replaces it, an older one does not', function (): void {
    HarvestedMedian::factory()->create(['district_code' => 'yunusobod', 'value_usd' => 650, 'updated' => '2026-11-12']);

    harvestComparison(['updated' => '2026-11-11', 'value' => 500]);
    expect(harvestedRow()['value_usd'] ?? null)->toBe(650);

    harvestComparison(['updated' => '2026-11-12', 'value' => 660]);
    expect(harvestedRow()['value_usd'] ?? null)->toBe(660);
});

it('raises LegacyCardFetched once per cache miss of a legacy card, with its district, rooms, deal and comparison', function (): void {
    Http::preventStrayRequests();
    Sleep::fake();
    config(['legacy.media.public_url' => LegacyFixtures::MEDIA, 'legacy.rate.per_second' => 1000, 'contacts.author_key_secret' => str_repeat('h', 40)]);
    Feature::globally()->activate('source.listings.card', ['everyone' => 'legacy']);
    Sanctum::actingAs(User::factory()->create(), ['app:read']);
    LegacyListingsHttp::fake();
    Event::fake([LegacyCardFetched::class]);

    $card = $this->getJson('/api/v1/listings/100001')->assertOk();
    $this->getJson('/api/v1/listings/100001')->assertOk();

    Event::assertDispatchedTimes(LegacyCardFetched::class, 1);
    Event::assertDispatched(LegacyCardFetched::class, fn (LegacyCardFetched $event): bool => $event->number === 100001
        && $event->districtCode === $card->json('data.district.code')
        && $event->rooms === $card->json('data.rooms')
        && $event->deal === $card->json('data.deal')
        && $event->comparison?->value === (float) $card->json('data.comparison.value'));
});

it('finds the district row, else the city row, each only while fresh', function (): void {
    HarvestedMedian::factory()->create(['district_code' => '', 'value_usd' => 550, 'updated' => '2026-11-01']);
    HarvestedMedian::factory()->create(['district_code' => 'yunusobod', 'value_usd' => 650, 'updated' => '2026-11-01']);
    HarvestedMedian::factory()->create(['district_code' => 'chilonzor', 'value_usd' => 450, 'updated' => '2026-10-04']);

    expect(MedianBook::for('tashkent', 'yunusobod', 2)?->value_usd)->toBe(650)
        ->and(MedianBook::for('tashkent', 'chilonzor', 2)?->value_usd)->toBe(550)
        ->and(MedianBook::for('tashkent', 'mirobod', 2)?->value_usd)->toBe(550)
        ->and(MedianBook::for('tashkent', null, 2)?->value_usd)->toBe(550)
        ->and(MedianBook::for('tashkent', 'yunusobod', 3))->toBeNull()
        ->and(MedianBook::for('tashkent', 'yunusobod', 2, 'sale'))->toBeNull()
        ->and(MedianBook::for('samarkand', null, 2))->toBeNull();

    $this->travelTo('2027-01-01 09:00:00');
    expect(MedianBook::for('tashkent', 'yunusobod', 2))->toBeNull();
});
