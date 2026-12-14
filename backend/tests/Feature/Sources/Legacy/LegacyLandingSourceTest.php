<?php

use App\Exceptions\Sources\SourceUnavailable;
use App\Models\ListingMark;
use App\Models\ListingRef;
use App\Services\Sources\Legacy\LegacyLandingSource;
use App\Services\Sources\SourceContext;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config([
        'legacy.fake' => false,
        'legacy.landing.base_url' => 'https://landing.example',
        'legacy.landing.fresh_seconds' => 10,
        'legacy.landing.stale_seconds' => 7200,
        'legacy.cache.after_failure' => 60,
        'brand.bot_username' => 'homi_fixture_bot',
    ]);

    $this->landing = app(LegacyLandingSource::class);
    $this->context = SourceContext::system();
    $this->body = file_get_contents(resource_path('fixtures/legacy/landing/live.json'));
    $this->freezeTime();
});

it('keeps raw file metadata and answers fresh reads without a request', function (): void {
    $modified = 'Mon, 14 Dec 2026 10:00:00 GMT';
    Http::fakeSequence()->push($this->body, 200, ['ETag' => '"v1"', 'Last-Modified' => $modified]);
    $live = $this->landing->live($this->context);

    expect($live->generatedAt)->toBe('2026-12-14T10:00:00+00:00')
        ->and(Cache::get('legacy:landing:live'))->toBe([
            'body' => $this->body,
            'etag' => '"v1"',
            'last_modified' => $modified,
            'fetched_at' => now()->getTimestamp(),
            'checked_at' => now()->getTimestamp(),
        ]);

    $this->travel(9)->seconds();
    expect($this->landing->live($this->context)->generatedAt)->toBe($live->generatedAt);
    Http::assertSentCount(1);
});

it('serves a concurrent caller the last copy while one stale request revalidates under the lock', function (): void {
    $attempt = 0;
    Http::fake(function (Request $request) use (&$attempt) {
        if (++$attempt === 1) {
            return Http::response($this->body, 200, ['ETag' => '"v1"']);
        }

        expect($attempt)->toBe(2)
            ->and($request->hasHeader('If-None-Match', '"v1"'))->toBeTrue()
            ->and(Cache::lock('legacy:landing:live:refresh')->get())->toBeFalse()
            ->and(app(LegacyLandingSource::class)->live($this->context)->day)->toBe(154);

        return Http::response('', 304);
    });

    $first = $this->landing->live($this->context);
    $fetchedAt = now()->getTimestamp();
    expect($first->generatedAt)->toBe(now()->utc()->toIso8601String());

    $this->travel(10)->seconds();
    expect($this->landing->live($this->context)->generatedAt)->toBe($first->generatedAt)
        ->and(Cache::get('legacy:landing:live')['fetched_at'])->toBe($fetchedAt)
        ->and(Cache::get('legacy:landing:live')['checked_at'])->toBe($fetchedAt + 10);

    $this->travel(9)->seconds();
    $this->landing->live($this->context);
    Http::assertSentCount(2);
});

it('serves stale data on fetch failure with a cooldown and a warning at most once per hour', function (): void {
    $warnings = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$warnings): void {
        if ($log->message === 'landing.serving_stale') {
            $warnings[] = $log->context;
        }
    });

    Http::fakeSequence()->push($this->body)->whenEmpty(Http::response('', 500));
    $this->landing->live($this->context);
    $this->travel(10)->seconds();

    expect($this->landing->live($this->context)->day)->toBe(154)
        ->and($this->landing->live($this->context)->day)->toBe(154)
        ->and($warnings)->toBe([['file' => 'live.json']]);
    Http::assertSentCount(3);

    $this->travel(61)->seconds();
    expect($this->landing->live($this->context)->day)->toBe(154)
        ->and($warnings)->toHaveCount(1);
    Http::assertSentCount(5);

    $this->travel(3600)->seconds();
    expect($this->landing->live($this->context)->day)->toBe(154)
        ->and($warnings)->toHaveCount(2);

    $this->travel(3600)->seconds();
    expect(fn () => $this->landing->live($this->context))->toThrow(SourceUnavailable::class);
});

it('returns unavailable when a cold fetch fails and cools down', function (): void {
    Http::fakeSequence()->push('', 500)->push('', 500);

    expect(fn () => $this->landing->live($this->context))->toThrow(SourceUnavailable::class)
        ->and(fn () => $this->landing->live($this->context))->toThrow(SourceUnavailable::class);
    Http::assertSentCount(2);
});

it('returns unavailable immediately when the refresh lock is busy without a copy', function (): void {
    Http::fake();
    $lock = Cache::lock('legacy:landing:live:refresh', 35);
    expect($lock->get())->toBeTrue();

    try {
        expect(fn () => $this->landing->live($this->context))->toThrow(SourceUnavailable::class);
    } finally {
        $lock->release();
    }

    Http::assertNothingSent();
});

it('keeps the old file on HTML or a changed JSON shape and logs the contract failure', function (string $badFile, int $requests): void {
    $badBody = $badFile === 'html' ? '<html>Oops</html>' : file_get_contents(resource_path('fixtures/legacy/landing/live.missing_key.json'));
    Http::fakeSequence()->push($this->body)->whenEmpty(Http::response($badBody, 200, ['ETag' => '"bad"']));
    $problems = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$problems): void {
        if ($log->message === 'landing.legacy_contract_error') {
            $problems[] = $log->context;
        }
    });

    $this->landing->live($this->context);
    $stored = Cache::get('legacy:landing:live');
    $this->travel(10)->seconds();

    expect($this->landing->live($this->context)->day)->toBe(154)
        ->and(Cache::get('legacy:landing:live'))->toBe($stored)
        ->and($problems)->toBe([['file' => 'live.json']]);
    Http::assertSentCount($requests);
})->with([['html', 3], ['shape', 2]]);

it('localizes every locale from reference data and keeps an unknown legacy name', function (string $locale, string $localName): void {
    Http::fakeSequence()->push($this->body);

    $live = $this->landing->live(SourceContext::system($locale));

    expect($live->latest[0]->district->name)->toBe($localName)
        ->and($live->latest[2]->district->name)->toBe('Тестовый район');
})->with([['ru', 'Мирзо-Улугбек'], ['uz', 'Mirzo Ulugʻbek'], ['en', 'Mirzo Ulugbek']]);

it('keeps legacy names when reference data is unavailable', function (): void {
    config(['sources.capabilities.reference.drivers.stub' => null]);
    Http::fakeSequence()->push($this->body);

    expect($this->landing->live($this->context)->latest[0]->district->name)->toBe('Мирзо-Улугбекский (файл)');
});

it('filters both withdrawn states on each live and pins answer using one batched query', function (): void {
    config(['legacy.fake' => true]);
    $this->landing->live($this->context);
    $this->landing->pins('rent', $this->context);

    ListingRef::factory()->create(['listing_number' => 920001, 'gone_at' => now()]);
    ListingMark::factory()->create(['listing_number' => 920002, 'taken_down_at' => now()]);
    DB::enableQueryLog();

    try {
        $live = $this->landing->live($this->context);
        $pins = $this->landing->pins('rent', $this->context);

        expect(array_column($live->latest, 'number'))->not->toContain(920001, 920002)
            ->and(array_column($pins->pins, 'number'))->not->toContain(920001, 920002)
            ->and($live->latest[0]->number)->toBe(920003)
            ->and($pins->pins[0]->number)->toBe(920003);

        $withdrawals = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'listing_refs') || str_contains($query['query'], 'listing_marks'));
        expect($withdrawals)->toHaveCount(2);
    } finally {
        DB::disableQueryLog();
    }
});

it('fails closed and logs when the bot username is missing', function (): void {
    config(['brand.bot_username' => null]);
    Http::fakeSequence()->push($this->body);
    Event::fake([MessageLogged::class]);

    expect(fn () => $this->landing->live($this->context))->toThrow(SourceUnavailable::class)
        ->and(Cache::has('legacy:landing:live'))->toBeTrue();

    Event::assertDispatched(MessageLogged::class, fn (MessageLogged $log): bool => $log->message === 'landing.bot_username_missing'
        && $log->context === ['file' => 'live.json']);
});
