<?php

use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Illuminate\Routing\Route;
use Tests\Support\ContractSamples;
use Tests\Support\OpenApiSchema;

function landingDriverDocument(): array
{
    static $document = null;

    $config = Scramble::getGeneratorConfig(Scramble::DEFAULT_API)->cloneWithoutExposing();
    $config->routes(static fn (Route $route): bool => $route->named('api.v1.landing.*'));

    return $document ??= app(Generator::class)->generate($config)->spec();
}

it('validates the stub and legacy answers against the same landing schema', function (string $path, string $operation, string $feature): void {
    config(['legacy.fake' => true, 'brand.bot_username' => 'homi_fixture_bot']);
    $schema = OpenApiSchema::fromDocument(landingDriverDocument());

    foreach (['stub', 'legacy'] as $driver) {
        ContractSamples::useDriver([$feature], $driver);
        $response = $this->getJson("/api/v1{$path}")->assertOk()->assertJsonPath('meta.source', $driver);
        $body = (string) $response->getContent();

        expect($schema->errors("GET {$operation}", 200, $body))->toBe([])
            ->and($body)->not->toContain('LegacyLandingFixtureBot', '"since"', '"dots"', '"phone"', '"author"', '"text"');
    }
})->with([
    ['/landing/live', '/landing/live', 'source.landing.live'],
    ['/landing/pins?deal=rent', '/landing/pins', 'source.landing.pins'],
    ['/landing/pins?deal=sale', '/landing/pins', 'source.landing.pins'],
]);

it('documents both methods with response headers, a bodyless 304 and the 503 error', function (): void {
    $document = landingDriverDocument();

    foreach (['/landing/live', '/landing/pins'] as $path) {
        $responses = $document['paths'][$path]['get']['responses'];

        expect($responses)->toHaveKeys(['200', '304', '503'])
            ->and($responses['200']['headers'])->toHaveKeys(['ETag', 'Cache-Control', 'Last-Modified', 'Vary'])
            ->and($responses['304']['headers'])->toHaveKeys(['ETag', 'Cache-Control', 'Vary'])
            ->and($responses['304'])->not->toHaveKey('content')
            ->and($responses['503']['headers'])->toHaveKey('Cache-Control');
    }

    expect($document['components']['schemas']['LandingPinResource']['properties']['floors_total']['type'])
        ->toBe(['integer', 'null']);
});

it('switches on the legacy driver and resets back to the stub in the isolated test database', function (): void {
    config(['legacy.fake' => true]);
    $args = ['feature' => 'source.landing.live', '--by' => 'wp-60-test', '--reason' => 'local check'];

    $this->getJson('/api/v1/landing/live')->assertOk()->assertJsonPath('meta.source', 'stub');
    $this->artisan('sources:set', $args + ['driver' => 'legacy'])->assertSuccessful();
    $this->getJson('/api/v1/landing/live')->assertOk()->assertJsonPath('meta.source', 'legacy');
    $this->artisan('sources:reset', $args + ['--all' => true])->assertSuccessful();
    $this->getJson('/api/v1/landing/live')->assertOk()->assertJsonPath('meta.source', 'stub');
});
