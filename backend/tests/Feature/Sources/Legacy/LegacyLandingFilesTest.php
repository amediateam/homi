<?php

use App\Exceptions\Sources\LegacyContractError;
use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Sources\Legacy\LegacyBreaker;
use App\Services\Sources\Legacy\LegacyClient;
use App\Services\Sources\Legacy\LegacyFakeServer;
use App\Services\Sources\Legacy\LegacyLandingFiles;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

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
