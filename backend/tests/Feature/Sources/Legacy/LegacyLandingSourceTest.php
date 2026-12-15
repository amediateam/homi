<?php

use App\Exceptions\Sources\SourceUnavailable;
use App\Models\ListingMark;
use App\Models\ListingRef;
use App\Services\Parsing\PiiMasker;
use App\Services\Sources\Legacy\LegacyLandingSource;
use App\Services\Sources\Legacy\Translators\LandingLiveTranslator;
use App\Services\Sources\Legacy\Translators\LandingPinsTranslator;
use App\Services\Sources\SourceContext;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Laravel\Pennant\Feature;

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

it('keeps upstream metadata with the projection and answers fresh reads without a request', function (): void {
    $modified = 'Mon, 14 Dec 2026 10:00:00 GMT';
    Http::fakeSequence()->push($this->body, 200, ['ETag' => '"v1"', 'Last-Modified' => $modified]);
    $live = $this->landing->live($this->context);

    expect($live->generatedAt)->toBe('2026-12-14T10:00:00+00:00')
        ->and(array_diff_key(Cache::get('legacy:landing:live'), ['body' => true, 'projected' => true]))->toBe([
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
    $warnings = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$warnings): void {
        if ($log->message === 'landing.serving_stale') {
            $warnings[] = $log->context;
        }
    });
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
        ->and(Cache::get('legacy:landing:live')['checked_at'])->toBe($fetchedAt + 10)
        ->and($warnings)->toBe([['file' => 'live.json']]);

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
        ->and($problems)->toBe([[
            'path' => 'live.json',
            'problem' => $badFile === 'html' ? 'invalid JSON' : 'missing or not a list',
            'keys' => $badFile === 'html' ? [] : ['latest'],
        ]]);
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

        expect(array_column($live->latest, 'number'))->not->toContain(920001)->not->toContain(920002)
            ->and(array_column($pins->pins, 'number'))->not->toContain(920001)->not->toContain(920002)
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

it('stores only usable landing fields and leaves translation identical to the raw fixture', function (string $file, string $fixture): void {
    $decode = fn (string $body): array => json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    $raw = $decode(file_get_contents(resource_path("fixtures/legacy/landing/{$fixture}.json")));
    $raw['unknown'] = 'Unknown top-level data';
    $items = $file === 'live' ? 'latest' : 'pins';
    $raw[$items][0]['unknown'] = 'Unknown item data';
    $raw[$items][] = array_replace($raw[$items][0], ['id' => 999001, 'rooms' => 'invalid']);
    $raw[$items][] = 'invalid item';

    Http::fakeSequence()->push($raw, 200, ['ETag' => '"fixture"']);
    if ($file === 'live') {
        $this->landing->live($this->context);
    } else {
        $this->landing->pins(substr($file, 5), $this->context);
    }

    $entry = Cache::get("legacy:landing:{$file}");
    $projection = $decode($entry['body']);
    expect($entry['etag'])->toBe('"fixture"')
        ->and($projection)->not->toHaveKeys(['unknown'])
        ->and($projection[$items][0])->not->toHaveKey('unknown')
        ->and($projection[$items][0])->not->toHaveKey('link')
        ->and(array_column($projection[$items], 'id'))->not->toContain(999001);

    if ($file === 'live') {
        expect($projection)->not->toHaveKey('since')
            ->and($projection['showcase']['rent'])->not->toHaveKey('total')
            ->and($projection['showcase']['rent'])->not->toHaveKey('owners');
    } else {
        expect($projection)->not->toHaveKey('dots')
            ->and(array_column($projection['medians'] ?? [], 'district_code'))->each->not->toStartWith('pt:');
        if ($fixture === 'pins-rent.phone') {
            expect(array_column($projection[$items], 'id'))->toBe([920003]);
        }
    }

    foreach (['Мирзо-Улугбек', 'Mirzo Ulugʻbek', 'Mirzo Ulugbek'] as $name) {
        $translate = fn (array $data, bool $projected = false): object => $file === 'live'
            ? LandingLiveTranslator::translate($data, 'fixture-date', ['mirzo_ulugbek' => $name], projected: $projected)
            : LandingPinsTranslator::translate($data, substr($file, 5), 'fixture-date', ['mirzo_ulugbek' => $name], projected: $projected);
        expect($translate($projection, projected: true))->toEqual($translate($raw));
    }
})->with([
    ['live', 'live'],
    ['pins:rent', 'pins-rent'],
    ['pins:rent', 'pins-rent.phone'],
    ['pins:sale', 'pins-sale'],
]);

it('logs one count per text drop reason per fetch and keeps the projection on revalidation', function (): void {
    $file = json_decode($this->body, true, flags: JSON_THROW_ON_ERROR);
    $file['latest'][0]['district'] = '@fixture_agent';
    $file['latest'][1]['district'] = 'fixture@example.test';
    $file['latest'][2]['district'] = '@'.str_repeat('ў', 64);
    Http::fakeSequence()->push($file, 200, ['ETag' => '"fixture"'])->push('', 304);
    $warnings = [];
    Event::listen(MessageLogged::class, function (MessageLogged $log) use (&$warnings): void {
        if (in_array($log->message, ['landing.contact_in_item', 'landing.text_too_long'], true)) {
            $warnings[] = [$log->message, $log->context];
        }
    });

    $first = $this->landing->live($this->context);
    $body = Cache::get('legacy:landing:live')['body'];
    expect(array_column($first->latest, 'number'))->toBe([920004, 920005, 920006])
        ->and($body)->not->toContain('fixture_agent')->not->toContain('fixture@example.test')->not->toContain('@'.str_repeat('ў', 64));

    $this->landing->live($this->context);
    $this->travel(10)->seconds();
    $this->landing->live($this->context);

    expect(Cache::get('legacy:landing:live')['body'])->toBe($body)
        ->and($warnings)->toBe([
            ['landing.contact_in_item', ['file' => 'live.json', 'count' => 2]],
            ['landing.text_too_long', ['file' => 'live.json', 'count' => 1]],
        ]);
    Http::assertSentCount(2);
});

it('stores all valid latest items and fills a withdrawn slot with the seventh', function (): void {
    $file = json_decode($this->body, true, flags: JSON_THROW_ON_ERROR);
    $file['latest'][] = array_replace($file['latest'][5], ['id' => 920007]);
    $file['latest'][] = array_replace($file['latest'][5], ['id' => 920008]);
    Http::fakeSequence()->push($file);

    expect(array_column($this->landing->live($this->context)->latest, 'number'))->toBe(range(920001, 920006));
    $stored = json_decode(Cache::get('legacy:landing:live')['body'], true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($stored['latest'], 'id'))->toBe(range(920001, 920008));

    ListingMark::factory()->create(['listing_number' => 920001, 'taken_down_at' => now()]);

    expect(array_column($this->landing->live($this->context)->latest, 'number'))->toBe(range(920002, 920007));
    Http::assertSentCount(1);
});

it('filters aliases of a gone or taken-down survivor in one query per answer', function (): void {
    config(['legacy.fake' => true]);
    $survivor = 990001;
    ListingRef::factory()->create(['listing_number' => $survivor, 'gone_at' => now()]);
    ListingMark::factory()->create(['listing_number' => 990002, 'taken_down_at' => now()]);
    ListingRef::factory()->create(['listing_number' => 920001, 'merged_into' => $survivor]);
    ListingRef::factory()->create(['listing_number' => 920002, 'merged_into' => 990002]);
    ListingRef::factory()->create(['listing_number' => 920003, 'merged_into' => 990003]);
    $this->landing->live($this->context);
    $this->landing->pins('rent', $this->context);
    DB::enableQueryLog();

    try {
        $live = $this->landing->live($this->context);
        $pins = $this->landing->pins('rent', $this->context);
        expect(array_column($live->latest, 'number'))->not->toContain(920001)->not->toContain(920002)
            ->and(array_column($pins->pins, 'number'))->not->toContain(920001)->not->toContain(920002)
            ->and($live->latest[0]->number)->toBe(920003)
            ->and($pins->pins[0]->number)->toBe(920003);
        $withdrawalQueries = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'listing_refs') || str_contains($query['query'], 'listing_marks'));
        expect($withdrawalQueries)->toHaveCount(2);
    } finally {
        DB::disableQueryLog();
    }
});

it('keeps a Last-Modified generated date and the projection on an upstream 304', function (): void {
    $modified = gmdate('D, d M Y H:i:s \G\M\T', strtotime('2026-12-14T10:00:00+00:00'));
    Http::fakeSequence()
        ->push($this->body, 200, ['Last-Modified' => $modified, 'ETag' => '"fixture"'])
        ->push('', 304, ['Last-Modified' => 'Mon, 14 Dec 2026 20:00:00 GMT']);

    expect($this->landing->live($this->context)->generatedAt)->toBe('2026-12-14T10:00:00+00:00');
    $before = Cache::get('legacy:landing:live');
    $this->travel(10)->seconds();

    expect($this->landing->live($this->context)->generatedAt)->toBe('2026-12-14T10:00:00+00:00')
        ->and(Cache::get('legacy:landing:live'))->toBe(array_replace($before, ['checked_at' => $before['checked_at'] + 10]));
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('If-Modified-Since', $modified)
        && $request->hasHeader('If-None-Match', '"fixture"'));
    Http::assertSentCount(2);
});

it('keeps the prior projection when a revalidation returns an oversized body', function (bool $declared): void {
    $oversized = $this->body.str_repeat(' ', 2 * 1024 * 1024);
    Http::fakeSequence()->push($this->body, 200, ['ETag' => '"before"'])
        ->push($oversized, 200, $declared ? ['Content-Length' => (string) strlen($oversized)] : []);

    $before = $this->landing->live($this->context);
    $entry = Cache::get('legacy:landing:live');
    $this->travel(10)->seconds();
    expect($this->landing->live($this->context))->toEqual($before)
        ->and(Cache::get('legacy:landing:live'))->toBe($entry);
    Http::assertSentCount(2);
})->with(['declared' => [true], 'unknown length' => [false]]);

it('ignores a warm raw cache entry and uses an unconditional fetch', function (int $upstreamStatus): void {
    Feature::globally()->activate('source.landing.live', ['everyone' => 'legacy']);
    Http::fakeSequence()->push($this->body, $upstreamStatus)->push('', 503);
    $stored = [
        'body' => $this->body,
        'etag' => '"old"',
        'last_modified' => 'Mon, 14 Dec 2026 10:00:00 GMT',
        'fetched_at' => now()->getTimestamp(),
        'checked_at' => now()->getTimestamp(),
    ];
    Cache::put('legacy:landing:live', $stored, 7200);

    $response = $this->getJson('/api/v1/landing/live');
    $current = Cache::get('legacy:landing:live');

    if ($upstreamStatus === 200) {
        $response->assertOk()->assertJsonPath('data.day', 154);
        expect($current['projected'])->toBeTrue()
            ->and($current['body'])->not->toContain('LegacyLandingFixtureBot')->not->toContain('"since"');
        Http::assertSentCount(1);
    } else {
        $response->assertServiceUnavailable();
        expect($current['projected'] ?? null)->toBeNull();
        Http::assertSentCount(2);
    }

    Http::assertNotSent(fn (Request $request): bool => $request->hasHeader('If-None-Match') || $request->hasHeader('If-Modified-Since'));
})->with(['successful fetch' => [200], 'failing fetch' => [503]]);

it('answers from a stored projection without scanning its text again', function (string $file, string $fixture, string $items, string $field): void {
    $raw = json_decode(file_get_contents(resource_path("fixtures/legacy/landing/{$fixture}.json")), true, flags: JSON_THROW_ON_ERROR);
    $text = str_repeat('a.', 27).'invalid';
    $raw[$items][0][$field] = $text;
    $raw[$items][0]['district_code'] = 'fixture_unknown';
    Http::fakeSequence()->push($raw);
    $this->landing->refresh($file);

    $limit = ini_set('pcre.backtrack_limit', '10');

    try {
        // A second contact scan would fail closed and drop the first row.
        expect(PiiMasker::containsContact($text))->toBeTrue();
        $item = $file === 'live'
            ? $this->landing->live($this->context)->latest[0]
            : $this->landing->pins('rent', $this->context)->pins[0];
    } finally {
        ini_set('pcre.backtrack_limit', $limit);
    }

    expect($item->number)->toBe(920001)
        ->and($file === 'live' ? $item->district?->name : $item->point)->toBe($text);
    Http::assertSentCount(1);
})->with([
    ['live', 'live', 'latest', 'district'],
    ['pins:rent', 'pins-rent', 'pins', 'point'],
]);

it('still validates the row shape of a stored projection', function (string $file, string $fixture, string $items): void {
    Http::fakeSequence()->push(file_get_contents(resource_path("fixtures/legacy/landing/{$fixture}.json")));
    $this->landing->refresh($file);
    $key = "legacy:landing:{$file}";
    $entry = Cache::get($key);
    $projection = json_decode($entry['body'], true, flags: JSON_THROW_ON_ERROR);
    $projection[$items][0]['rooms'] = 'invalid';
    $entry['body'] = json_encode($projection, JSON_THROW_ON_ERROR);
    Cache::put($key, $entry, 7200);

    $answer = $file === 'live' ? $this->landing->live($this->context)->latest : $this->landing->pins('rent', $this->context)->pins;

    expect($answer[0]->number)->toBe(920002);
    Http::assertSentCount(1);
})->with([
    ['live', 'live', 'latest'],
    ['pins:rent', 'pins-rent', 'pins'],
]);
