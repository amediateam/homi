<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

/*
 * WP-70, "Performance budgets": `perf:burst` measures a local or staging host only, never production, with a token it
 * takes from the environment and never prints; a refusal sends nothing.
 */

const PERF_BURST_VARIABLE = 'HOMI_TEST_PERF_BURST_TOKEN';

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->token = '41|'.str_repeat('Ab3', 16);
    putenv(PERF_BURST_VARIABLE.'='.$this->token);
    config(['app.url' => 'https://api.homi.loc']);

    /** Runs the command; the exit code and the output. */
    $this->burst = function (string $method, array $options = []): array {
        $exit = Artisan::call('perf:burst', ['method' => $method, ...$options]);

        return [$exit, Artisan::output()];
    };
});

afterEach(function (): void {
    putenv(PERF_BURST_VARIABLE);
});

it('refuses to run in the production environment, whatever the host', function (): void {
    Http::fake();
    $this->app->instance('env', 'production');

    [$exit, $output] = ($this->burst)('reference', ['--base-url' => 'https://api.homi.loc']);

    expect($exit)->toBe(1)->and($output)->toContain('perf:burst does not run in the production environment.');
    Http::assertNothingSent();
});

it('refuses a host that is, or may be, production, and sends nothing', function (string $url): void {
    Http::fake();

    [$exit, $output] = ($this->burst)('me', ['--base-url' => $url, '--token-env' => PERF_BURST_VARIABLE]);

    expect($exit)->toBe(1)
        ->and(preg_replace('/\s+/', ' ', $output))->toContain('The host is, or may be, a production host.')
        ->and($output)->not->toContain($this->token);
    Http::assertNothingSent();
})->with([
    'the production API' => 'https://api.homi.uz',
    'the production site' => 'https://homi.uz',
    'production with a trailing dot' => 'https://api.homi.uz.',
    'production in capitals' => 'https://API.HOMI.UZ',
    'a foreign host' => 'https://api.example.test',
    'an address of a server' => 'https://203.0.113.5',
    'a host that ends like an allowed one' => 'https://evilhomi.loc',
    'an allowed host in front of a foreign one' => 'https://api.homi.loc.example.test',
    'an allowed host as the user part' => 'https://api.homi.loc@api.homi.uz',
    'a host that ends like staging' => 'https://notstaging.homi.uz',
    'a backslash in front of an allowed host' => 'https://homi.uz\\.staging.homi.uz',
]);

it('refuses plain http outside this machine, which would send the token in clear text', function (string $url): void {
    Http::fake();

    [$exit, $output] = ($this->burst)('me', ['--base-url' => $url, '--token-env' => PERF_BURST_VARIABLE]);

    expect($exit)->toBe(1)->and(preg_replace('/\s+/', ' ', $output))->toContain('Plain http would send the token in clear text');
    Http::assertNothingSent();
})->with(['http://api.staging.homi.uz', 'http://staging.homi.uz:8080']);

it('refuses the configured address when it is a production host', function (): void {
    Http::fake();
    config(['app.url' => 'https://api.homi.uz']);

    expect(($this->burst)('reference')[0])->toBe(1);
    Http::assertNothingSent();
});

it('refuses an address that is no http origin', function (string $url): void {
    Http::fake();

    [$exit, $output] = ($this->burst)('reference', ['--base-url' => $url]);

    expect($exit)->toBe(1)->and($output)->toContain('must be an http(s) origin');
    Http::assertNothingSent();
})->with(['another scheme' => 'ftp://api.homi.loc', 'no scheme' => 'api.homi.loc', 'no host' => 'https://']);

it('refuses a method outside its list', function (string $method): void {
    Http::fake();

    [$exit, $output] = ($this->burst)($method, ['--token-env' => PERF_BURST_VARIABLE]);

    expect($exit)->toBe(1)->and($output)->toContain('Unknown method.')->not->toContain($this->token);
    Http::assertNothingSent();
})->with(['an unknown one' => 'nothing', 'the listing card, which counts opened cards' => 'listings/100001', 'a path out of v1' => '../internal/metrics', 'an empty one' => '']);

it('refuses a missing or wrongly shaped token and does not print what it read', function (?string $variable, ?string $value, string $message): void {
    Http::fake();
    $value === null ? putenv(PERF_BURST_VARIABLE) : putenv(PERF_BURST_VARIABLE.'='.$value);

    [$exit, $output] = ($this->burst)('me', $variable === null ? [] : ['--token-env' => $variable]);

    expect($exit)->toBe(1)->and(preg_replace('/\s+/', ' ', $output))->toContain($message);

    if ($value !== null && $value !== '') {
        expect($output)->not->toContain($value)->not->toContain(substr($value, 0, 12));
    }

    Http::assertNothingSent();
})->with([
    'no --token-env' => [null, null, 'The method me needs --token-env'],
    'a variable that is not set' => [PERF_BURST_VARIABLE, null, 'is not set or holds no API token of HOMI'],
    'an empty variable' => [PERF_BURST_VARIABLE, '', 'is not set or holds no API token of HOMI'],
    'a bot token named by mistake' => [PERF_BURST_VARIABLE, '700100200:'.str_repeat('b', 35), 'is not set or holds no API token of HOMI'],
    'a token without its id' => [PERF_BURST_VARIABLE, str_repeat('Ab3', 16), 'is not set or holds no API token of HOMI'],
    'a token with a line break' => [PERF_BURST_VARIABLE, '41|'.str_repeat('Ab3', 16)."\n", 'is not set or holds no API token of HOMI'],
]);

it('refuses a count or a concurrency out of range', function (array $options, string $option): void {
    Http::fake();

    [$exit, $output] = ($this->burst)('reference', $options);

    expect($exit)->toBe(1)->and($output)->toContain($option.' takes whole numbers from 1 to');
    Http::assertNothingSent();
})->with([
    'no requests' => [['--requests' => '0'], '--requests'],
    'too many requests' => [['--requests' => '1001'], '--requests'],
    'a concurrency above the limit' => [['--concurrency' => '1,51'], '--concurrency'],
    'a concurrency that is no number' => [['--concurrency' => '1,'], '--concurrency'],
]);

it('counts the answers per status and sends the token to the measured host only', function (): void {
    $answers = Http::sequence();
    foreach ([200, 200, 200, 429, 503, 200, 200, 200, 200, 429] as $status) {
        $answers->push(['success' => $status === 200], $status);
    }
    Http::fake(['api.homi.loc/*' => $answers]);

    [$exit, $output] = ($this->burst)('listings/count', ['--requests' => '5', '--concurrency' => '1,2', '--token-env' => PERF_BURST_VARIABLE]);

    $rows = array_values(array_filter(explode("\n", $output), fn (string $line): bool => preg_match('/^\|\s*\d/', $line) === 1));
    expect($exit)->toBe(0)
        ->and($output)->toContain('GET https://api.homi.loc/api/v1/listings/count')
        ->toContain('Not every request got a 2xx answer')
        ->not->toContain($this->token)->not->toContain(explode('|', $this->token)[1])
        ->and($rows)->toHaveCount(2)
        ->and($rows[0])->toMatch('/^\| 1\s+\| 5\s+\|.*\| 200: 3, 429: 1, 503: 1\s*\|$/')
        ->and($rows[1])->toMatch('/^\| 2\s+\| 5\s+\|.*\| 200: 4, 429: 1\s*\|$/');

    Http::assertSentCount(10);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->url() === 'https://api.homi.loc/api/v1/listings/count?city=tashkent&deal=rent_long'
        && $request->hasHeader('Authorization', 'Bearer '.$this->token));
});

it('measures a public method without a token, even when one is named', function (): void {
    Http::fake(['staging.homi.uz/*' => Http::response(['success' => true])]);

    [$exit, $output] = ($this->burst)('reference', ['--base-url' => 'https://staging.homi.uz', '--requests' => '2', '--concurrency' => '1', '--token-env' => PERF_BURST_VARIABLE]);

    expect($exit)->toBe(0)->and($output)->toContain('200: 2')->not->toContain('Not every request');
    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $request): bool => $request->hasHeader('Authorization'));
});

it('fails when no answer is a 2xx, and does not print the token of a refused or failed request', function (Closure $answer, string $status): void {
    Http::fake(['api.homi.loc/*' => $answer]);

    [$exit, $output] = ($this->burst)('me', ['--requests' => '2', '--concurrency' => '1', '--token-env' => PERF_BURST_VARIABLE]);

    expect($exit)->toBe(1)
        ->and($output)->toContain($status.': 2')->toContain('A burst got no 2xx answer')
        ->not->toContain($this->token)->not->toContain(explode('|', $this->token)[1]);
})->with([
    'refused' => [fn () => Http::response(['code' => 'unauthenticated'], 401), '401'],
    'redirected, which is not followed' => [fn () => Http::response('', 302, ['Location' => 'https://api.homi.uz/api/v1/me']), '302'],
    'no connection' => [fn (Request $request) => throw new ConnectionException('Failed with '.$request->header('Authorization')[0]), 'no answer'],
]);
