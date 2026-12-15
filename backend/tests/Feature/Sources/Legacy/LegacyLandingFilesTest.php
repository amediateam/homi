<?php

use App\Exceptions\Sources\LegacyContractError;
use App\Exceptions\Sources\SourceUnavailable;
use App\Providers\SourceServiceProvider;
use App\Services\Sources\Legacy\LegacyBreaker;
use App\Services\Sources\Legacy\LegacyClient;
use App\Services\Sources\Legacy\LegacyFakeServer;
use App\Services\Sources\Legacy\LegacyLandingFiles;
use GuzzleHttp\Exception\ResponseException;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Utils;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Psr\Http\Message\StreamInterface;

beforeEach(function (): void {
    config([
        'legacy.fake' => false,
        'legacy.landing.base_url' => 'https://landing.example',
        'legacy.base_url' => 'https://legacy.example',
        'legacy.service_key' => 'synthetic-legacy-service-key',
        'legacy.auth.header' => 'X-Synthetic-Key',
    ]);
    Sleep::fake();
    $this->files = app(LegacyLandingFiles::class);
});

it('sends no auth header and uses the landing timeout and JSON accept header', function (): void {
    Http::fake(function (Request $request, array $options) {
        expect($request->url())->toBe('https://landing.example/data/live.json')
            ->and($request->hasHeader('X-Synthetic-Key'))->toBeFalse()
            ->and($request->hasHeader('Accept', 'application/json'))->toBeTrue()
            ->and($request->hasHeader('If-None-Match'))->toBeFalse()
            ->and($request->hasHeader('If-Modified-Since'))->toBeFalse()
            ->and($options['timeout'])->toBe(10)
            ->and($options['connect_timeout'])->toBe(config('legacy.connect_timeout'))
            ->and($options['allow_redirects'])->toBeFalse();

        return Http::response('{}');
    });

    expect($this->files->fetch('live')['body'])->toBe('{}');
    Http::assertSentCount(1);
});

it('sends both validators with a stored body and keeps the 200 metadata on a 304', function (): void {
    $modified = 'Mon, 14 Dec 2026 10:00:00 GMT';
    Http::fakeSequence()->push('{}', 200, ['ETag' => '"v1"', 'Last-Modified' => $modified])->push('', 304);
    $first = $this->files->fetch('pins:rent');
    $this->travel(5)->seconds();
    $checked = $this->files->fetch('pins:rent', $first);

    expect($checked)->toBe(array_replace($first, ['checked_at' => $first['checked_at'] + 5]));
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('If-None-Match', '"v1"') && $request->hasHeader('If-Modified-Since', $modified));
});

it('rejects a cold 304 without retrying', function (): void {
    Http::fakeSequence()->push('', 304);

    expect(fn () => $this->files->fetch('live'))->toThrow(LegacyContractError::class);
    Http::assertSentCount(1);
});

it('retries a connection failure, a server error or invalid JSON once', function (string $failure): void {
    $attempt = 0;
    Http::fake(function (Request $request) use (&$attempt, $failure) {
        if (++$attempt === 2) {
            return Http::response('{}');
        }

        return match ($failure) {
            'connection' => Http::failedConnection()($request),
            'server' => Http::response('', 500),
            'json' => Http::response('{"incomplete":', 200),
        };
    });

    expect($this->files->fetch('live')['body'])->toBe('{}')
        ->and($attempt)->toBe(2);
})->with(['connection', 'server', 'json']);

it('gives the second landing attempt only the remaining fetch budget', function (): void {
    config(['legacy.landing.timeout' => 1, 'legacy.connect_timeout' => 1]);
    $attempts = 0;
    Http::fake(function (Request $request, array $options) use (&$attempts) {
        if (++$attempts === 1) {
            // Let the transport use more than three seconds of the four-second fetch budget.
            usleep(3_100_000);

            return Http::failedConnection()($request);
        }

        expect($options['timeout'])->toBeGreaterThan(0)->toBeLessThan(1)
            ->and($options['read_timeout'])->toBe($options['timeout'])
            ->and($options['connect_timeout'])->toBe($options['timeout']);

        return Http::response('{}');
    });

    expect($this->files->fetch('live')['body'])->toBe('{}')
        ->and($attempts)->toBe(2)
        ->and(LegacyLandingFiles::refreshSeconds())->toBe(9);
});

it('bounds the transport buffer while the handler enforces the timeout', function (): void {
    Utils::setDefaultHandlerFactory(fn () => function ($request, array $options) {
        $sink = $options['sink'] ?? null;
        expect($options['stream'] ?? false)->toBeFalse()
            ->and($sink)->toBeInstanceOf(StreamInterface::class);

        $size = 2 * 1024 * 1024;
        expect($sink->write('{}'))->toBe(2)
            ->and($sink->write(str_repeat(' ', $size - 2)))->toBe($size - 2);
        expect(fn () => $sink->write(' '))->toThrow(LegacyContractError::class)
            ->and($sink->getSize())->toBe($size);

        return Http::response('{}');
    });

    try {
        Http::allowStrayRequests(['https://landing.example/data/live.json']);
        expect($this->files->fetch('live')['body'])->toBe('{}');
    } finally {
        Utils::setDefaultHandlerFactory(null);
    }
});

it('does not retry a 4xx or retry more than once', function (): void {
    Http::fakeSequence()->push('', 404)->push('', 500)->push('', 500)->push('{}');

    expect(fn () => $this->files->fetch('live'))->toThrow(SourceUnavailable::class);
    Http::assertSentCount(1);
    expect(fn () => $this->files->fetch('live'))->toThrow(SourceUnavailable::class);
    Http::assertSentCount(3);
});

it('keeps the two breakers isolated in both directions', function (): void {
    config(['legacy.breaker.failures' => 1, 'legacy.rate.per_second' => 100]);
    Http::fake([
        'landing.example/*' => Http::sequence()->push('', 503)->push('', 503)->push('{}'),
        'legacy.example/*' => Http::sequence()->push('{}')->push('', 503)->push('', 503),
    ]);

    expect(fn () => $this->files->fetch('live'))->toThrow(SourceUnavailable::class)
        ->and(Cache::has('legacy:landing:breaker:open_until'))->toBeTrue()
        ->and(app(LegacyBreaker::class)->isOpen())->toBeFalse()
        ->and(app(LegacyClient::class)->get('/api/meta'))->toBe([]);

    expect(fn () => $this->files->fetch('live'))->toThrow(SourceUnavailable::class);
    Http::assertSentCount(3);
    Cache::forget('legacy:landing:breaker:open_until');

    expect(fn () => app(LegacyClient::class)->get('/api/meta'))->toThrow(SourceUnavailable::class)
        ->and(app(LegacyBreaker::class)->isOpen())->toBeTrue()
        ->and(Cache::has('legacy:landing:breaker:open_until'))->toBeFalse()
        ->and($this->files->fetch('live')['body'])->toBe('{}');
});

it('serves only landing files before API authentication on the configured fake origin', function (string $origin): void {
    config(['legacy.fake' => true, 'legacy.landing.base_url' => $origin]);
    Http::fake();
    $fake = app(LegacyFakeServer::class)->factory();

    foreach (['live' => 'live', 'pins:rent' => 'pins-rent', 'pins:sale' => 'pins-sale'] as $key => $name) {
        $file = $this->files->fetch($key);
        expect($file['body'])->toBe(file_get_contents(resource_path("fixtures/legacy/landing/{$name}.json")))
            ->and($fake->get("{$origin}/data/{$name}.json")->status())->toBe(200)
            ->and($this->files->fetch($key, $file)['fetched_at'])->toBe($file['fetched_at']);
    }

    expect($fake->get("{$origin}/data/live.missing_key.json")->status())->toBe(404)
        ->and($fake->get("{$origin}/api/meta")->status())->toBe(404)
        ->and($fake->get('https://legacy.example/api/meta')->status())->toBe(401);
    Http::assertNothingSent();
})->with(['https://legacy-landing.invalid', 'https://custom-landing.example']);

it('rejects an oversized landing stream without retrying or recording a breaker failure', function (bool $declared, int $status): void {
    $cap = 2 * 1024 * 1024;
    $bytesRead = 0;
    $stream = new PumpStream(function (int $length) use ($cap, &$bytesRead): string|false {
        $length = min($length, $cap + 8192 - $bytesRead);
        $bytesRead += $length;

        return $length === 0 ? false : str_repeat(' ', $length);
    });

    config(['legacy.breaker.failures' => 1]);
    Http::fake(fn () => Http::response($stream, $status, $declared ? ['Content-Length' => (string) ($cap + 8192)] : []));

    expect(fn () => $this->files->fetch('live'))->toThrow(LegacyContractError::class)
        ->and($bytesRead)->toBe($declared ? 0 : $cap + 1)
        ->and(Cache::has('legacy:landing:breaker:failures'))->toBeFalse()
        ->and(Cache::has('legacy:landing:breaker:open_until'))->toBeFalse();
    Http::assertSentCount(1);
})->with(['declared' => [true], 'unknown length' => [false]])->with([200, 500]);

it('rejects oversized landing bodies from the transport callbacks', function (string $callback, int $status): void {
    $cap = 2 * 1024 * 1024;
    $attempts = 0;
    config(['legacy.breaker.failures' => 1]);
    Http::fake(function (Request $request, array $options) use ($callback, $status, $cap, &$attempts) {
        $attempts++;
        expect($options[$callback] ?? null)->toBeCallable();
        $check = $options[$callback];
        $response = new Response($status, ['Content-Length' => (string) ($cap + 1)]);

        try {
            if ($callback === 'on_headers') {
                $check(new Response($status, ['Content-Length' => (string) $cap]));
                $check($response);
            } else {
                $check(0, $cap, 0, 0);
                $check(0, $cap + 1, 0, 0);
            }
        } catch (LegacyContractError $error) {
            // Both Guzzle handlers may wrap a callback failure with the response status.
            throw new ResponseException('Callback aborted the transfer', $request->toPsrRequest(), $response, $error);
        }

        return Http::response('{}');
    });

    expect(fn () => $this->files->fetch('live'))->toThrow(LegacyContractError::class)
        ->and($attempts)->toBe(1)
        ->and(Cache::has('legacy:landing:breaker:open_until'))->toBeFalse();
})->with(['on_headers', 'progress'])->with([200, 500]);

it('identifies both breaker prefixes on their open and close warnings', function (): void {
    config(['legacy.breaker.failures' => 1, 'legacy.rate.per_second' => 100]);
    Http::fake([
        'landing.example/*' => Http::sequence()->push('', 503)->push('', 503)->push('{}'),
        'legacy.example/*' => Http::sequence()->push('', 503)->push('', 503)->push('{}'),
    ]);
    $lines = [];
    Log::listen(function (MessageLogged $entry) use (&$lines): void {
        if (in_array($entry->message, ['The legacy breaker opened.', 'The legacy breaker closed.'], true)) {
            $lines[] = [$entry->level, $entry->message, $entry->context['breaker'] ?? null];
        }
    });

    expect(fn () => $this->files->fetch('live'))->toThrow(SourceUnavailable::class)
        ->and(fn () => app(LegacyClient::class)->get('/api/meta'))->toThrow(SourceUnavailable::class);
    $this->travel(config('legacy.breaker.open_for'))->seconds();
    $this->files->fetch('live');
    app(LegacyClient::class)->get('/api/meta');

    expect($lines)->toBe([
        ['warning', 'The legacy breaker opened.', 'legacy:landing:breaker'],
        ['warning', 'The legacy breaker opened.', 'legacy:breaker'],
        ['warning', 'The legacy breaker closed.', 'legacy:landing:breaker'],
        ['warning', 'The legacy breaker closed.', 'legacy:breaker'],
    ]);
});

it('refuses to boot with a non-HTTPS landing origin in protected environments', function (string $environment, string $origin): void {
    $this->app->instance('env', $environment);
    config(['legacy.landing.base_url' => $origin]);

    expect(fn () => (new SourceServiceProvider($this->app))->boot())
        ->toThrow(LogicException::class, 'LEGACY_LANDING_URL must use HTTPS');
})->with(['staging', 'production', 'preview'])->with(['http://landing.example', '//landing.example', 'https:landing.example']);

it('allows the landing origin to boot in the supported environments', function (string $environment, string $origin): void {
    $this->app->instance('env', $environment);
    config(['legacy.landing.base_url' => $origin]);

    expect(fn () => (new SourceServiceProvider($this->app))->boot())->not->toThrow(LogicException::class);
})->with([
    ['staging', 'https://127.0.0.1'],
    ['production', 'HTTPS://landing.example'],
    ['preview', 'https://landing.example'],
    ['local', 'http://landing.example'],
    ['testing', 'http://landing.example'],
]);

it('accepts a valid JSON stream exactly at the byte cap', function (): void {
    $cap = 2 * 1024 * 1024;
    $body = '{}'.str_repeat(' ', $cap - 2);
    Http::fakeSequence()->push($body);

    expect($this->files->fetch('live')['body'])->toBe($body);
    Http::assertSentCount(1);
});
