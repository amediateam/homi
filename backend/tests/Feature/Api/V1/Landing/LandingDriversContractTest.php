<?php

use App\Services\Parsing\PiiMasker;
use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Tests\Support\ContractSamples;
use Tests\Support\NativeListings;
use Tests\Support\OpenApiSchema;

function landingDriverDocument(): array
{
    static $document = null;

    $config = Scramble::getGeneratorConfig(Scramble::DEFAULT_API)->cloneWithoutExposing();
    $config->routes(static fn (Route $route): bool => $route->named('api.v1.landing.*'));

    return $document ??= app(Generator::class)->generate($config)->spec();
}

it('validates the stub, legacy and native answers against the same landing schema', function (string $path, string $operation, string $feature): void {
    config(['legacy.fake' => true, 'brand.bot_username' => 'homi_fixture_bot', 'owner.public' => true]);
    NativeListings::publish();
    $schema = OpenApiSchema::fromDocument(landingDriverDocument());

    foreach (['stub', 'legacy', 'native'] as $driver) {
        ContractSamples::useDriver([$feature], $driver);
        $response = $this->getJson("/api/v1{$path}")->assertOk()->assertJsonPath('meta.source', $driver);
        $body = (string) $response->getContent();

        expect($schema->errors("GET {$operation}", 200, $body))->toBe([])
            ->and($body)->not->toContain('LegacyLandingFixtureBot')->not->toContain('"since"')->not->toContain('"dots"')->not->toContain('"phone"')->not->toContain('"author"')->not->toContain('"text"');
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
    config(['legacy.fake' => true, 'brand.bot_username' => 'homi_fixture_bot']);
    $args = ['feature' => 'source.landing.live', '--by' => 'wp-60-test', '--reason' => 'local check'];

    $this->getJson('/api/v1/landing/live')->assertOk()->assertJsonPath('meta.source', 'stub');
    $this->artisan('sources:set', $args + ['driver' => 'legacy'])->assertSuccessful();
    $this->getJson('/api/v1/landing/live')->assertOk()->assertJsonPath('meta.source', 'legacy');
    $this->artisan('sources:reset', $args + ['--all' => true])->assertSuccessful();
    $this->getJson('/api/v1/landing/live')->assertOk()->assertJsonPath('meta.source', 'stub');
});

it('scans every response string from the landing phone and contact fixtures', function (string $kind): void {
    config([
        'legacy.fake' => false,
        'legacy.landing.base_url' => 'https://landing.example',
        'legacy.landing.media_public_url' => 'https://media.example/ls',
        'brand.bot_username' => 'homi_fixture_bot',
    ]);
    $modified = 'Mon, 14 Dec 2026 10:00:00 GMT';

    if ($kind === 'phone') {
        $fixture = file_get_contents(resource_path('fixtures/legacy/landing/pins-rent.phone.json'));
        $path = 'pins';
        $items = 'pins';
        $survivor = 920003;
        $allowed = ['data.pins.0.photo_url' => 'https://media.example/ls/fixture-rent_3.webp'];
    } else {
        $fixture = json_decode(file_get_contents(resource_path('fixtures/legacy/landing/live.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach (['https://example.test/contact', '＠fixture_agent', 'fixture@example.test', '4111-1111-1111-1111', '1234567'] as $index => $contact) {
            $fixture['latest'][$index]['district'] = $contact;
        }
        $path = 'live';
        $items = 'latest';
        $survivor = 920006;
        $allowed = [
            'data.now' => '2026-12-14T15:00:00+05:00',
            'data.latest.0.seen_at' => '2026-12-14T14:53:30+05:00',
        ];
    }

    $allowed += [
        'data.generated_at' => '2026-12-14T10:00:00+00:00',
        "data.{$items}.0.link" => "https://t.me/homi_fixture_bot?startapp=l_{$survivor}-web",
    ];
    Http::fakeSequence()->push($fixture, 200, ['Last-Modified' => $modified]);
    ContractSamples::useDriver(["source.landing.{$path}"], 'legacy');

    $response = $this->getJson("/api/v1/landing/{$path}")->assertOk()->assertJsonPath('meta.source', 'legacy');
    $matched = array_filter(Arr::dot($response->json()), fn (mixed $value): bool => is_string($value) && PiiMasker::containsContact($value));

    ksort($matched);
    ksort($allowed);
    expect($matched)->toBe($allowed)
        ->and(array_column($response->json("data.{$items}"), 'number'))->toBe([$survivor]);
})->with(['phone', 'contact']);
