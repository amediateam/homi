<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Pennant\Feature;

beforeEach(function (): void {
    config([
        'legacy.landing.base_url' => 'https://legacy-landing.invalid',
        'legacy.fake' => false,
    ]);
});

it('skips the unconfigured origin with one line and no requests', function (): void {
    Http::fake();
    $this->artisan('landing:refresh')
        ->expectsOutput('Legacy landing origin is unconfigured.')
        ->assertSuccessful();
    Http::assertNothingSent();
});

it('asks the old site for nothing on a server, unless a rule names it (WP-111)', function (): void {
    config(['legacy.landing.base_url' => 'https://landing.example']);
    Http::fake(['*' => Http::response('', 404)]);
    app()->instance('env', 'production');

    try {
        $this->artisan('landing:refresh')->assertSuccessful();
        Http::assertNothingSent();
        Feature::globally()->activate('source.landing.pins', ['everyone' => 'legacy']);
        $this->artisan('landing:refresh')->assertFailed();
    } finally {
        app()->instance('env', 'testing');
    }
});

it('refreshes all three files with the fake on at the default origin', function (): void {
    config(['legacy.fake' => true]);
    Http::fake();

    $this->artisan('landing:refresh')->assertSuccessful();

    expect(Cache::has('legacy:landing:live'))->toBeTrue()
        ->and(Cache::has('legacy:landing:pins:rent'))->toBeTrue()
        ->and(Cache::has('legacy:landing:pins:sale'))->toBeTrue();
    Http::assertNothingSent();
});

it('revalidates fresh files conditionally and succeeds with a last good copy', function (): void {
    $requests = [];
    Http::fake(function (Request $request) use (&$requests) {
        $name = basename($request->url());
        $requests[] = [$name, $request->hasHeader('If-None-Match', '"v1"'), $request->hasHeader('If-Modified-Since', 'Mon, 14 Dec 2026 10:00:00 GMT')];

        if ($request->hasHeader('If-None-Match')) {
            return $name === 'live.json' ? Http::response('', 502) : Http::response('', 304);
        }

        return Http::response(file_get_contents(resource_path("fixtures/legacy/landing/{$name}")), 200, [
            'ETag' => '"v1"',
            'Last-Modified' => 'Mon, 14 Dec 2026 10:00:00 GMT',
        ]);
    });
    config(['legacy.landing.base_url' => 'https://landing.example']);

    $this->artisan('landing:refresh')->assertSuccessful();
    $this->artisan('landing:refresh')->assertSuccessful();

    expect($requests)->toBe([
        ['live.json', false, false],
        ['pins-rent.json', false, false],
        ['pins-sale.json', false, false],
        ['live.json', true, true],
        ['live.json', true, true],
        ['pins-rent.json', true, true],
        ['pins-sale.json', true, true],
    ]);
});

it('exits non-zero for an unusable file and still refreshes the others', function (): void {
    config(['legacy.landing.base_url' => 'https://landing.example']);
    Http::fake(function (Request $request) {
        $name = basename($request->url());

        return $name === 'live.json'
            ? Http::response('', 404)
            : Http::response(file_get_contents(resource_path("fixtures/legacy/landing/{$name}")));
    });

    $this->artisan('landing:refresh')->assertFailed();
    Http::assertSentCount(3);
    expect(Cache::has('legacy:landing:live'))->toBeFalse()
        ->and(Cache::has('legacy:landing:pins:rent'))->toBeTrue()
        ->and(Cache::has('legacy:landing:pins:sale'))->toBeTrue();
});

it('schedules the refresh every ten minutes on one server with a ten-minute overlap lock', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains($event->command ?? '', 'landing:refresh'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/10 * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->expiresAt)->toBe(10)
        ->and($event->onOneServer)->toBeTrue();
});

it('tries again during the request failure cooldown', function (): void {
    config(['legacy.landing.base_url' => 'https://landing.example', 'legacy.cache.after_failure' => 300]);
    $requests = 0;
    Http::fake(function (Request $request) use (&$requests) {
        $name = basename($request->url());
        if ($name === 'live.json' && ++$requests === 1) {
            return Http::response('', 404);
        }

        return Http::response(file_get_contents(resource_path("fixtures/legacy/landing/{$name}")));
    });

    $this->artisan('landing:refresh')->assertFailed();
    expect(Cache::has('legacy:landing:live:down'))->toBeTrue();

    $this->artisan('landing:refresh')->assertSuccessful();
    expect($requests)->toBe(2)
        ->and(Cache::has('legacy:landing:live'))->toBeTrue()
        ->and(Cache::has('legacy:landing:live:down'))->toBeFalse();
});
