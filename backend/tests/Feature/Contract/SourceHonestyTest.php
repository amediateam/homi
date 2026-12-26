<?php

use App\Models\SourceFlagChange;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use Laravel\Pennant\Feature;
use Tests\Support\ContractSamples;
use Tests\Support\NativeListings;

/*
 * WP-48 part A, `SourceHonestyTest`: `meta.source` tells the truth, and once stubs are forbidden on a server
 * (`SOURCES_ALLOW_STUB=false`) no answer comes from a stub.
 *
 * - Native methods answer `native`, `POST /settings/card-sample` too since WP-57 sends the card (B12): where stubs are
 *   forbidden it gives the native answer, not `503`. A listing method under the legacy driver may carry
 *   `origin: native` items (WP-86) and still answers `legacy`.
 * - With stubs forbidden, `sources:set … stub` is refused, a `stub` default and a stored rule naming `stub` both answer
 *   `503 source_unavailable`, and a walk over every `GET` method with the ten features on `legacy` finds no stub answer.
 */

/** The ten features of reference and listing data that part B moves to `legacy`. */
const HONEST_FEATURES = [
    'source.reference', 'source.cities',
    'source.listings.feed', 'source.listings.count', 'source.listings.new', 'source.listings.flow', 'source.listings.map',
    'source.listings.card', 'source.listings.contact', 'source.listings.translation',
];

beforeEach(function (): void {
    $this->user = ContractSamples::prepare();
});

/**
 * The samples of `GET` methods only.
 *
 * @template TSample of array
 *
 * @param  array<string, TSample>  $samples
 * @return array<string, TSample>
 */
function honestGets(array $samples, int $operationIndex): array
{
    return array_filter($samples, fn (array $sample): bool => str_starts_with($sample[$operationIndex], 'GET '));
}

it('answers native from every native method that names its source', function (string $operation, Closure $request, int $status): void {
    /** @var TestResponse $response */
    $response = $request($this->user)->assertStatus($status);

    if ($status === 204) {
        expect($response->getContent())->toBe('');

        return;
    }

    $response->assertJsonPath('meta.source', 'native');
})->with(ContractSamples::native());

it('answers legacy for a page that holds owner listings', function (): void {
    ContractSamples::useDriver(HONEST_FEATURES, 'legacy');
    $number = NativeListings::publish()->number;

    $response = test()->getJson('/api/v1/listings?'.ContractSamples::SEARCH)->assertOk()->assertJsonPath('meta.source', 'legacy');

    expect(collect($response->json('data'))->firstWhere('number', $number))->toMatchArray(['origin' => 'native']);
});

describe('with stubs forbidden', function (): void {
    beforeEach(function (): void {
        config(['sources.allow_stub' => false]);
    });

    it('answers native for a page of owner listings', function (): void {
        $this->artisan('reference:load')->assertSuccessful();
        ContractSamples::useDriver(HONEST_FEATURES, 'native');
        [, , $request] = ContractSamples::flagged()['GET /listings'];

        $request('native')->assertOk()
            ->assertJsonPath('meta.source', 'native')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.origin', 'native');
    });

    it('refuses to store a stub rule for any feature', function (string $feature): void {
        $this->artisan('sources:set', ['feature' => $feature, 'driver' => 'stub', '--by' => 'operator', '--reason' => 'WP-48'])->assertFailed();

        expect(SourceFlagChange::query()->count())->toBe(0);
    })->with([...HONEST_FEATURES, 'source.landing.live', 'source.landing.pins']);

    it('answers 503 source_unavailable for a stub default and for a stored stub rule', function (array $features, string $operation, Closure $request): void {
        $request('stub')->assertStatus(503)->assertJsonPath('code', 'source_unavailable');

        foreach ($features as $feature) {
            Feature::globally()->activate($feature, ['everyone' => 'stub']);
        }

        Feature::flushCache();

        $response = $request('stub')->assertStatus(503)->assertJsonPath('code', 'source_unavailable');
        expect(ContractSamples::contractErrors($operation, $response))->toBe([]);
    })->with(ContractSamples::flagged());

    it('answers the card sample natively, without an error report', function (): void {
        Exceptions::fake();

        $response = test()->postJson('/api/v1/settings/card-sample')->assertOk()->assertJsonPath('meta.source', 'native');

        expect(ContractSamples::contractErrors('POST /settings/card-sample', $response))->toBe([]);
        Exceptions::assertNothingReported();
    });

    it('finds no stub answer on a flagged GET method once the ten features run on legacy', function (array $features, string $operation, Closure $request, int $status, array $sources): void {
        ContractSamples::useDriver(HONEST_FEATURES, 'legacy');
        if (str_starts_with($operation, 'GET /landing/')) {
            $request('legacy')->assertStatus(503)->assertJsonPath('code', 'source_unavailable');
            ContractSamples::useDriver($features, 'legacy');
        }

        $request('legacy')->assertStatus($status)->assertJsonPath('meta.source', $sources['legacy'] ?? 'legacy');
    })->with(honestGets(ContractSamples::flagged(), 1));

    it('finds no stub answer on a native GET method once the ten features run on legacy', function (string $operation, Closure $request, int $status): void {
        ContractSamples::useDriver(HONEST_FEATURES, 'legacy');

        $request($this->user)->assertStatus($status)->assertJsonPath('meta.source', 'native');
    })->with(honestGets(ContractSamples::native(), 0));
});
