<?php

use App\Models\ExchangeRate;
use App\Models\ReferenceArea;
use App\Models\ReferenceCity;
use App\Services\Reference\ReferenceFile;
use Carbon\CarbonImmutable;

/*
 * WP-96, `reference:load`: the committed data becomes rows, a second run changes nothing, the file is the truth for
 * cities and areas, and its rate never replaces a newer stored one.
 */

/** A copy of the committed data, changed by the test, that `reference.path` then names. */
function referenceFileWith(Closure $change): void
{
    $data = json_decode((string) file_get_contents(resource_path('reference/reference.json')), true, 32, JSON_THROW_ON_ERROR);
    $path = tempnam(sys_get_temp_dir(), 'reference');
    file_put_contents($path, json_encode($change($data), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    config(['reference.path' => $path]);
}

it('loads the cities, their districts and zones and the first rate, and runs again without a change', function (): void {
    $this->artisan('reference:load')->expectsOutputToContain('15 cities loaded.')->assertSuccessful();
    $ids = ReferenceCity::query()->orderBy('position')->pluck('id', 'code')->all();

    $this->artisan('reference:load')->assertSuccessful();

    expect(ReferenceCity::query()->orderBy('position')->pluck('id', 'code')->all())->toBe($ids)
        ->and(array_keys($ids))->toBe(array_column(app(ReferenceFile::class)->cities(), 'code'))
        ->and(ReferenceArea::query()->where('kind', ReferenceArea::DISTRICT)->count())->toBe(206)
        ->and(ReferenceArea::query()->where('kind', ReferenceArea::ZONE)->count())->toBe(2)
        ->and(ExchangeRate::query()->count())->toBe(1)
        ->and(ExchangeRate::query()->sole()->rate)->toBe(12106.23)
        ->and(ExchangeRate::query()->sole()->rated_on->toDateString())->toBe('2026-12-25');
});

it('removes what the file no longer names', function (): void {
    $this->artisan('reference:load')->assertSuccessful();
    referenceFileWith(function (array $data): array {
        $data['cities'] = [$data['cities'][0]];
        $data['cities'][0]['districts'] = array_slice($data['cities'][0]['districts'], 0, 2);

        return $data;
    });

    $this->artisan('reference:load')->assertSuccessful();

    expect(ReferenceCity::query()->pluck('code')->all())->toBe(['tashkent'])
        ->and(ReferenceArea::query()->where('kind', ReferenceArea::DISTRICT)->count())->toBe(2);
});

it('keeps a stored rate of the same or a later day, and replaces an older one', function (string $day, float $rate): void {
    ExchangeRate::factory()->create(['rate' => 12345.0, 'rated_on' => $day]);

    $this->artisan('reference:load')->assertSuccessful();

    expect(ExchangeRate::query()->sole()->rate)->toBe($rate);
})->with([
    'the same day' => ['2026-12-25', 12345.0],
    'a later day' => ['2027-01-10', 12345.0],
    'an older day' => ['2026-12-24', 12106.23],
]);

it('loads nothing from a file with a fault', function (Closure $change, string $fault): void {
    referenceFileWith($change);

    $this->artisan('reference:load')->expectsOutputToContain("Nothing loaded: {$fault}")->assertFailed();

    expect(ReferenceCity::query()->count())->toBe(0)->and(ExchangeRate::query()->count())->toBe(0);
})->with([
    'no city' => [fn (array $data): array => [...$data, 'cities' => []], 'The reference data has no city.'],
    'a city twice' => [fn (array $data): array => [...$data, 'cities' => [$data['cities'][0], $data['cities'][0]]], 'Repeated codes in "cities": tashkent.'],
    'a district without its Uzbek name' => [function (array $data): array {
        unset($data['cities'][0]['districts'][0]['name']['uz']);

        return $data;
    }, 'The field "uz" must be a string.'],
    'an appliance without a code' => [function (array $data): array {
        unset($data['appliances'][0]['code']);

        return $data;
    }, 'The field "code" must be a string.'],
    'a language without its name' => [function (array $data): array {
        unset($data['locales'][0]['name']);

        return $data;
    }, 'The field "name" must be a string.'],
    'a rate of zero' => [fn (array $data): array => [...$data, 'rate' => ['usd_uzs' => 0, 'date' => '2026-12-25']], 'The field "rate" must be a positive number'],
]);

it('ships a first rate that is not of a day still to come', function (): void {
    expect(app(ReferenceFile::class)->rate()['date'])
        ->toBeLessThanOrEqual(CarbonImmutable::now('Asia/Tashkent')->addDay()->toDateString());
});

it('is what the development seeder runs', function (): void {
    $this->seed();

    expect(ReferenceCity::query()->count())->toBe(15);
});
