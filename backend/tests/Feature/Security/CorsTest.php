<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Support\EnvOverride;

/*
 * WP-70, "Tests" row 4 (SEC-REQ-032, `config/cors.php`, ADR-0003): the API answers other origins only to the ones of
 * `CORS_ALLOWED_ORIGINS`, never `*` and never the origin that asked. With one allowed origin Laravel names it in every
 * answer, whoever asks ("Corrections as built"): the browser of a foreign origin compares the two and refuses, so the
 * cases assert what the header must not be, not that it is absent. The origins are set in each case, because the ones
 * of the environment are the developer's.
 */

const CORS_APP = 'https://app.homi.test';

const CORS_LANDING = 'https://homi.test';

beforeEach(function (): void {
    Http::preventStrayRequests();
    config(['cors.allowed_origins' => [CORS_LANDING, CORS_APP]]);
});

/** A read of a public method as the browser of the origin sends it. */
function corsRead(string $origin, string $uri = '/api/v1/cities'): TestResponse
{
    return test()->getJson($uri, ['Origin' => $origin]);
}

/** The question a browser asks before a call with a token and a JSON body. */
function corsPreflight(string $origin, string $uri = '/api/v1/settings', string $method = 'PATCH'): TestResponse
{
    return test()->call('OPTIONS', $uri, server: [
        'HTTP_ORIGIN' => $origin,
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => $method,
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type',
    ]);
}

/**
 * The parts of a header that lists values, in lower case and sorted.
 *
 * @return list<string>
 */
function corsList(TestResponse $response, string $header): array
{
    $values = array_map(trim(...), explode(',', strtolower((string) $response->headers->get($header))));
    sort($values);

    return $values;
}

dataset('foreign origins', [
    'another site' => ['https://evil.example'],
    'the app with another scheme' => ['http://app.homi.test'],
    'the app with a port' => [CORS_APP.':8443'],
    'the app as a prefix' => [CORS_APP.'.evil.example'],
    'the app as a suffix' => ['https://evil-app.homi.test'],
    'a subdomain of the landing' => ['https://other.homi.test'],
    'an opaque origin' => ['null'],
]);

dataset('allowed lists', [
    'none' => [[]],
    'one, which Laravel names to everybody' => [[CORS_APP]],
    'two' => [[CORS_LANDING, CORS_APP]],
]);

it('gives a foreign origin no permission to read an answer', function (string $origin, array $allowed): void {
    config(['cors.allowed_origins' => $allowed]);

    $response = corsRead($origin)->assertOk()->assertHeaderMissing('Access-Control-Allow-Credentials');

    expect($response->headers->get('Access-Control-Allow-Origin'))->toBe(count($allowed) === 1 ? CORS_APP : null)
        ->not->toBe('*')->not->toBe($origin);
})->with('foreign origins')->with('allowed lists');

it('gives a foreign origin no permission in a preflight', function (string $origin, array $allowed): void {
    config(['cors.allowed_origins' => $allowed]);

    $response = corsPreflight($origin)->assertNoContent()->assertHeaderMissing('Access-Control-Allow-Credentials');

    expect($response->headers->get('Access-Control-Allow-Origin'))->toBe(count($allowed) === 1 ? CORS_APP : null)
        ->not->toBe('*')->not->toBe($origin);

    if (count($allowed) !== 1) {
        $response->assertHeaderMissing('Access-Control-Allow-Methods')->assertHeaderMissing('Access-Control-Allow-Headers');
    }
})->with('foreign origins')->with('allowed lists');

it('names each allowed origin to itself, and tells caches that the answer differs by origin', function (string $origin): void {
    $response = corsRead($origin)->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', $origin)
        ->assertHeaderMissing('Access-Control-Allow-Credentials');

    expect(corsList($response, 'Vary'))->toContain('origin')
        ->and(corsList($response, 'Access-Control-Expose-Headers'))->toBe(['retry-after', 'x-ratelimit-limit', 'x-ratelimit-remaining']);
})->with([CORS_APP, CORS_LANDING]);

it('answers the preflight of the app without a token, with the methods and the headers its calls need', function (): void {
    $response = corsPreflight(CORS_APP)->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', CORS_APP)
        ->assertHeader('Access-Control-Max-Age', '7200')
        ->assertHeaderMissing('Access-Control-Allow-Credentials');

    expect(corsList($response, 'Access-Control-Allow-Methods'))->toBe(['delete', 'get', 'options', 'patch', 'post', 'put'])
        ->and(corsList($response, 'Access-Control-Allow-Headers'))->toBe(['accept', 'accept-language', 'authorization', 'content-type', 'idempotency-key', 'x-requested-with']);
});

it('lets the app read a refusal, so it can act on its code', function (): void {
    corsRead(CORS_APP, '/api/v1/me')->assertUnauthorized()->assertJsonPath('code', 'unauthenticated')
        ->assertHeader('Access-Control-Allow-Origin', CORS_APP);
    corsRead(CORS_APP, '/api/v1/no-such-method')->assertNotFound()->assertJsonPath('code', 'not_found')
        ->assertHeader('Access-Control-Allow-Origin', CORS_APP);
});

it('gives no origin a permission outside api/*', function (): void {
    corsRead(CORS_APP, '/up')->assertOk()->assertHeaderMissing('Access-Control-Allow-Origin');
});

it('reads explicit origins from the environment, without patterns or credentials', function (?string $value, array $origins): void {
    $config = EnvOverride::with('CORS_ALLOWED_ORIGINS', $value, fn (): array => require config_path('cors.php'));

    expect($config)->toMatchArray([
        'paths' => ['api/*'],
        'allowed_origins' => $origins,
        'allowed_origins_patterns' => [],
        'supports_credentials' => false,
    ])->and($config['allowed_methods'])->not->toContain('*')
        ->and($config['allowed_headers'])->not->toContain('*');
})->with([
    'unset' => [null, []],
    'blank' => ['', []],
    'spaces and empty parts' => [' '.CORS_LANDING.' , ,'.CORS_APP.',', [CORS_LANDING, CORS_APP]],
]);
