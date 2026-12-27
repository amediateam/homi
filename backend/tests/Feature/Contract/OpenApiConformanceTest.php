<?php

use App\Services\Sources\SourceManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\ContractSamples;
use Tests\Support\NativeListings;
use Tests\Support\RadarApi;

/*
 * WP-48 part A, `OpenApiConformanceTest`: every method of the committed contract (`docs/api/openapi.json`) is called —
 * the flagged methods once per bound driver, the native methods against real code with factories — and its answer is
 * validated against the method's schema by `Tests\Support\OpenApiSchema` (types, `required`, `enum`, `const`, `$ref`,
 * `anyOf`, arrays, nested objects; no formats). Error answers are validated against the shared `ApiError`. The last
 * test proves that no method of the file goes without a sample.
 */

beforeEach(function (): void {
    $this->user = ContractSamples::prepare();
    // The `native` reference driver (WP-96) answers from HOMI's own rows.
    $this->artisan('reference:load')->assertSuccessful();
});

it('answers each flagged method on every bound driver as the contract says', function (array $features, string $operation, Closure $request, int $status, array $sources, array $statuses = []): void {
    $drivers = app(SourceManager::class)->boundDrivers($features[0]);
    expect($drivers)->not->toBeEmpty();

    foreach ($drivers as $driver) {
        ContractSamples::useDriver($features, $driver);
        $expectedStatus = $statuses[$driver] ?? $status;
        $response = $request($driver)->assertStatus($expectedStatus);

        if ($expectedStatus === 404) {
            $response->assertJsonPath('code', 'not_found');
        } else {
            $response->assertJsonPath('meta.source', $sources[$driver] ?? $driver);
        }

        expect(ContractSamples::contractErrors($operation, $response))->toBe([], "{$operation} on {$driver}");
    }
})->with(ContractSamples::flagged());

it('answers an empty feed and a second page on the native driver as the contract says', function (bool $empty): void {
    ContractSamples::useDriver(['source.listings.feed'], 'native');
    $listingCount = $empty ? 1 : 6;

    for ($i = 0; $i < $listingCount; $i++) {
        NativeListings::publish();
    }

    $uri = '/api/v1/listings?'.ContractSamples::SEARCH.'&limit=5';

    if ($empty) {
        $uri .= '&price_max=1';
    } else {
        $cursor = test()->getJson($uri)->assertOk()->assertJsonCount(5, 'data')->json('meta.next_cursor');
        expect($cursor)->toBeString();
        $uri .= '&cursor='.urlencode((string) $cursor);
    }

    $response = test()->getJson($uri)->assertOk()
        ->assertJsonPath('meta.source', 'native')
        ->assertJsonCount($empty ? 0 : 1, 'data')
        ->assertJsonPath('meta.next_cursor', null);

    expect(ContractSamples::contractErrors('GET /listings', $response))->toBe([]);
})->with(['empty feed' => [true], 'second page' => [false]]);

it('answers each native method as the contract says', function (string $operation, Closure $request, int $status): void {
    $response = $request($this->user)->assertStatus($status);

    expect(ContractSamples::contractErrors($operation, $response))->toBe([]);
})->with([...ContractSamples::native(), ...ContractSamples::intake()]);

it('answers 401 in the shared error shape from every method that documents it, without a token', function (): void {
    $operations = array_values(array_filter(
        ContractSamples::schema()->operations(),
        fn (string $operation): bool => in_array(401, ContractSamples::schema()->statuses($operation), true),
    ));
    expect(count($operations))->toBeGreaterThan(50);

    app('auth')->forgetGuards();

    foreach ($operations as $operation) {
        [$method, $path] = explode(' ', $operation, 2);
        // Values that pass the routes' patterns (a listing number, ULIDs), so the request reaches the sign-in check.
        $ulid = '01JD7Z3K5V8N2Q4R6T8W0Y2A4C';
        $uri = strtr($path, ['{number}' => '100001', '{id}' => $ulid, '{photo}' => $ulid, '{media}' => $ulid, '{externalId}' => 'post-42:0']);
        $response = test()->json($method, '/api/v1'.$uri);

        expect($response->status())->toBe(401, $operation)
            ->and($response->json('code'))->toBe('unauthenticated', $operation)
            ->and(ContractSamples::contractErrors($operation, $response))->toBe([], $operation);
    }
});

it('answers each error code in the shared error shape', function (string $operation, Closure $request, int $status, string $code): void {
    $response = $request()->assertStatus($status)->assertJsonPath('code', $code);

    expect(ContractSamples::contractErrors($operation, $response))->toBe([]);
})->with([
    'access_denied' => ['GET /me', function (): TestResponse {
        config(['access.mode' => 'private']);

        return test()->getJson('/api/v1/me');
    }, 403, 'access_denied'],
    'radars_disabled' => ['POST /radars', function (): TestResponse {
        config(['radar.creation_enabled' => false]);

        return test()->postJson('/api/v1/radars', RadarApi::body());
    }, 403, 'radars_disabled'],
    'owner_disabled' => ['POST /owner/listings', function (): TestResponse {
        config(['owner.enabled' => false]);

        return test()->postJson('/api/v1/owner/listings', []);
    }, 403, 'owner_disabled'],
    'not_found' => ['GET /listings/{number}', fn (): TestResponse => test()->getJson('/api/v1/listings/999404'), 404, 'not_found'],
    'validation_failed' => ['GET /listings', fn (): TestResponse => test()->getJson('/api/v1/listings?'.ContractSamples::SEARCH.'&limit=0'), 422, 'validation_failed'],
    'translation_not_needed' => ['POST /listings/{number}/translation', fn (): TestResponse => test()->postJson('/api/v1/listings/100001/translation', [], ['Accept-Language' => 'ru']), 422, 'translation_not_needed'],
    'rate_limited' => ['GET /listings', fn (): TestResponse => test()->getJson('/api/v1/listings?'.ContractSamples::SEARCH, ['X-Stub-Scenario' => 'rate_limited']), 429, 'rate_limited'],
    'share_failed' => ['POST /listings/{number}/share', function (): TestResponse {
        config(['telegram.bot.username' => 'homi_contract_bot']);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'description' => 'Bad Request'], 400)]);

        return test()->postJson('/api/v1/listings/100001/share');
    }, 502, 'share_failed'],
    'landing_source_unavailable' => ['GET /landing/live', function (): TestResponse {
        config(['sources.allow_stub' => false]);

        return test()->getJson('/api/v1/landing/live');
    }, 503, 'source_unavailable'],
    'source_unavailable' => ['GET /listings/{number}', fn (): TestResponse => test()->getJson('/api/v1/listings/999503'), 503, 'source_unavailable'],
]);

it('has a sample for every method of the contract', function (): void {
    $sampled = [
        ...array_column(ContractSamples::flagged(), 1),
        ...array_column(ContractSamples::native(), 0),
        ...array_column(ContractSamples::intake(), 0),
    ];
    $sampled = array_values(array_unique($sampled));
    sort($sampled);

    expect(array_values(array_diff(ContractSamples::schema()->operations(), $sampled)))->toBe([])
        ->and(array_values(array_diff($sampled, ContractSamples::schema()->operations())))->toBe([]);
});
