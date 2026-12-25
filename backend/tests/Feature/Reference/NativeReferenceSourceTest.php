<?php

use App\Models\ExchangeRate;
use App\Models\ReferenceCity;
use App\Services\Sources\Native\NativeReferenceSource;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Pennant\Feature;

/*
 * WP-96, the `native` driver of the reference capability: the answers of `GET /reference` and `GET /cities` from HOMI's
 * own data. The first data is the stub fixtures', so the two drivers answer alike but for what HOMI does not have yet.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
});

function referenceDriver(string $driver): void
{
    Feature::globally()->activate('source.reference', ['everyone' => $driver]);
    Feature::globally()->activate('source.cities', ['everyone' => $driver]);
    Feature::flushCache();
}

it('answers the directories of the stub fixtures in every language', function (string $locale): void {
    $this->artisan('reference:load')->assertSuccessful();
    $headers = ['Accept-Language' => $locale];

    referenceDriver('stub');
    $stub = $this->getJson('/api/v1/reference', $headers)->assertOk()->json('data');

    referenceDriver('native');
    $native = $this->getJson('/api/v1/reference', $headers)->assertOk()->assertJsonPath('meta.source', 'native')->json('data');

    expect($native['rates'])->toBe(['usd_uzs' => 12106.23])
        ->and(array_column($native['cities'], 'has_median'))->toBe([false, false, false]);

    // What differs on purpose: the rate is HOMI's, and no city has medians without listings of its own.
    $stub['rates'] = $native['rates'];
    $stub['cities'] = array_map(fn (array $city): array => [...$city, 'has_median' => false], $stub['cities']);

    expect($native)->toBe($stub);
})->with(['ru', 'uz', 'en']);

it('counts no listings yet and names no typical price, with the presets of each city', function (): void {
    $this->artisan('reference:load')->assertSuccessful();
    referenceDriver('native');

    $response = $this->getJson('/api/v1/cities')->assertOk()->assertJsonPath('meta.source', 'native');
    $cities = $response->json('data');

    expect(array_column($cities, 'code'))->toBe(['tashkent', 'tashkent_region', 'andijan'])
        ->and(array_unique(array_merge(...array_map(array_values(...), array_column($cities, 'counts')))))->toBe([0])
        ->and($cities[1]['price_presets'])->toBe(['rent_long' => [200, 250, 300, 450]])
        // An object with no deal is `{}`, as the contract types it, never the list `[]`.
        ->and(substr_count((string) $response->getContent(), '"typical_price":{}'))->toBe(3);
});

it('answers 503 until the data is loaded', function (string $uri): void {
    referenceDriver('native');

    $this->getJson($uri)->assertStatus(503)->assertJsonPath('code', 'source_unavailable');

    $this->artisan('reference:load')->assertSuccessful();

    $this->getJson($uri)->assertOk();
})->with(['/api/v1/reference', '/api/v1/cities']);

it('answers 503 for the directories while no rate is stored', function (): void {
    ReferenceCity::factory()->create();
    referenceDriver('native');

    $this->getJson('/api/v1/reference')->assertStatus(503);
});

it('keeps the built directories until a load or a new rate drops them, but not the tile address', function (): void {
    $this->artisan('reference:load')->assertSuccessful();
    referenceDriver('native');
    $this->getJson('/api/v1/reference')->assertJsonPath('data.rates.usd_uzs', 12106.23);

    ExchangeRate::query()->update(['rate' => 13000]);
    config(['maps.tiles_url' => 'https://tiles.homi.loc/uz.pmtiles']);

    $this->getJson('/api/v1/reference')
        ->assertJsonPath('data.rates.usd_uzs', 12106.23)
        ->assertJsonPath('data.map.tiles_url', 'https://tiles.homi.loc/uz.pmtiles');

    $this->artisan('reference:load')->assertSuccessful();

    // The file's rate is of the same day as the stored one, so the stored one stays.
    $this->getJson('/api/v1/reference')->assertJsonPath('data.rates.usd_uzs', 13000);
});

it('keeps one answer per language, and a new rate drops them all', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-12-26 10:00', 'Asia/Tashkent'));
    $this->artisan('reference:load')->assertSuccessful();
    referenceDriver('native');
    $read = fn (string $locale) => $this->getJson('/api/v1/reference', ['Accept-Language' => $locale])->assertOk();

    expect(array_map(fn (string $locale) => $read($locale)->json('data.cities.0.name'), ['ru', 'uz', 'en']))
        ->toBe(['Ташкент', 'Toshkent', 'Tashkent']);

    Http::fake(['https://cbu.uz/*' => Http::response([['Ccy' => 'USD', 'Nominal' => '1', 'Rate' => '12150.50', 'Date' => '26.12.2026']])]);
    $this->artisan('reference:refresh-rate')->assertSuccessful();

    expect(array_map(fn (string $locale) => $read($locale)->json('data.rates.usd_uzs'), ['ru', 'uz', 'en']))
        ->toBe([12150.5, 12150.5, 12150.5]);
});

it('does not serve an answer whose build began before the drop', function (): void {
    $this->artisan('reference:load')->assertSuccessful();
    referenceDriver('native');
    $dropped = false;

    // A new rate lands right after the build has read the old one, before its answer is stored.
    DB::listen(function (QueryExecuted $query) use (&$dropped): void {
        if (! $dropped && str_contains($query->sql, 'exchange_rates')) {
            $dropped = true;
            ExchangeRate::query()->update(['rate' => 13000]);
            NativeReferenceSource::forget(Cache::store());
        }
    });

    $this->getJson('/api/v1/reference')->assertJsonPath('data.rates.usd_uzs', 12106.23);
    $this->getJson('/api/v1/reference')->assertJsonPath('data.rates.usd_uzs', 13000);
});

it('writes a city without price presets as an object, not a list', function (): void {
    ReferenceCity::factory()->create(['price_presets' => []]);
    referenceDriver('native');

    $response = $this->getJson('/api/v1/cities')->assertOk();

    expect((string) $response->getContent())->toContain('"price_presets":{}');
});

it('answers 503, not an error, when the data file cannot be read', function (): void {
    $this->artisan('reference:load')->assertSuccessful();
    referenceDriver('native');
    $path = tempnam(sys_get_temp_dir(), 'reference');
    file_put_contents($path, '{}');
    config(['reference.path' => $path]);

    $this->getJson('/api/v1/reference')->assertStatus(503)->assertJsonPath('code', 'source_unavailable');
});
