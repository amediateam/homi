<?php

use App\Models\User;
use App\Services\Sources\SourceManager;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Laravel\Pennant\Feature;
use Laravel\Sanctum\Sanctum;
use Tests\Support\ActionLogPartitions;
use Tests\Support\JsonShape;
use Tests\Support\LegacyFixtures;
use Tests\Support\LegacyListingsHttp;
use Tests\Support\NativeListings;

/*
 * WP-48 part A, `DriverParityTest`: every sample request of the flagged methods runs once per driver bound for its
 * capability unless listed as an exception and must answer the same status and shape (`JsonShape`, compared both
 * ways: same keys at every depth, same types, `null` fits any type, an
 * array's shape is the union of its elements'), with `meta.source` naming the driver. Switching a flag therefore
 * cannot change what the frontend receives. A failure is fixed in the translator or the stub fixture, never by
 * loosening the comparison (RK-26).
 *
 * Legacy answers come from the golden fixtures through `LegacyListingsHttp` (`LegacyFakeServer`); a sample that needs
 * another legacy answer (an empty page) overrides it in its own closure. No request leaves the test.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    Sleep::fake();
    Date::setTestNow('2026-11-27 09:00:00');
    ActionLogPartitions::cover(now());
    config(['legacy.media.public_url' => LegacyFixtures::MEDIA, 'legacy.rate.per_second' => 1000]);
    LegacyListingsHttp::fake();
    Sanctum::actingAs(User::factory()->telegram()->create(), ['app:read', 'app:write']);
    // The `native` reference driver answers from HOMI's own rows.
    test()->artisan('reference:load')->assertSuccessful();
});

/*
 * `native` has no typical prices for cities. Remove that field from every driver's cities before comparing shapes.
 * `NativeReferenceSourceTest` asserts the native values.
 */
const PARITY_NATIVE_LACKS = 'typical_price';

// The native listing driver serves owner listings only and has no flow widen options.
const PARITY_NATIVE_UNSUPPORTED_SAMPLES = [
    'flow, a narrow search with widen options',
    'card 100001 (rent, apartment)',
    'card 100002 (rent, house, link only)',
    'card 100004 (rent, commercial)',
    'card 100005 (daily, apartment)',
    'card 100009 (sale, house)',
    'card 100011 (sale, land)',
    'card 100014 (minimal)',
    'card 100024 (no phone)',
    'card, preview=1',
    'card, a merged number',
    'card, en',
    'contact, a listing with a phone',
    'contact, link only',
    'translation, uz',
    'translation, en',
];

/** The default search of the Mini App (WP-24). */
const PARITY_SEARCH = 'city=tashkent&deal=rent_long';

/** A narrow search that returns flow widen options on `stub` and `legacy`. */
const PARITY_NARROW = 'city=tashkent&deal=rent_long&rooms[]=1&price_max=300';

/** Puts the features of a sample on one driver for everyone. */
function parityUse(array $features, string $driver): void
{
    foreach ($features as $feature) {
        Feature::globally()->activate($feature, ['everyone' => $driver]);
    }

    Feature::flushCache();
}

/**
 * The raw forms of every synthetic phone number of the stub catalogue and of the golden fixtures (DEC-52), whether a
 * number field or a number written inside a text: the international, national and spaced forms a text could carry.
 * Only masked forms may reach a card or a translation.
 *
 * @return list<string>
 */
function parityRawPhones(): array
{
    $numbers = [];
    $files = [...glob(resource_path('fixtures/legacy/*.json')) ?: [], ...glob(resource_path('fixtures/v1/listings/*.json')) ?: []];

    foreach ($files as $file) {
        $decoded = json_decode((string) file_get_contents($file), true);
        $decoded = is_array($decoded) ? $decoded : [];

        array_walk_recursive($decoded, function (mixed $value, int|string $key) use (&$numbers): void {
            if (! is_string($value)) {
                return;
            }

            // A whole number field (`+998001234567`) or a number written inside a text (`+998 00 765 43 21`).
            preg_match_all('/\+998[\s\-()]*(\d{2})[\s\-()]*(\d{3})[\s\-()]*(\d{2})[\s\-()]*(\d{2})(?!\d)/', $value, $matches, PREG_SET_ORDER);

            foreach ($matches as $match) {
                $numbers[$match[1].$match[2].$match[3].$match[4]] = true;
            }
        });
    }

    $forms = [];

    foreach (array_keys($numbers) as $national) {
        $national = (string) $national;
        [$code, $a, $b, $c] = [substr($national, 0, 2), substr($national, 2, 3), substr($national, 5, 2), substr($national, 7, 2)];
        $forms = [...$forms, "+998{$national}", "998{$national}", $national, "{$code} {$a} {$b} {$c}", "{$code} {$a}-{$b}-{$c}", "({$code}) {$a}-{$b}-{$c}", "{$a}-{$b}-{$c}"];
    }

    return array_values(array_unique($forms));
}

/**
 * A `JsonShape` with `int` and `float` read as JSON's one `number` type: the contract types these fields `number` and
 * the client cannot tell `3` from `3.0`, so a page of whole areas on one driver and a fractional one on another is the
 * same shape. An `integer` field that carries a fraction is caught per driver by `OpenApiConformanceTest`.
 */
function parityShape(mixed $shape): mixed
{
    if (is_array($shape)) {
        return array_map(parityShape(...), $shape);
    }

    if (! is_string($shape)) {
        return $shape;
    }

    $types = array_unique(array_map(fn (string $type): string => in_array($type, ['int', 'float'], true) ? 'number' : $type, explode('|', $shape)));
    sort($types);

    return implode('|', $types);
}

/**
 * The samples: `[features, request, status, phone-free]`, keyed by a name whose first word is the method.
 *
 * @return array<string, array{0: list<string>, 1: Closure(string): TestResponse, 2: int, 3: bool}>
 */
function paritySamples(): array
{
    $get = fn (string $uri, string $locale = 'ru'): Closure => fn (string $driver): TestResponse => test()->getJson($uri, ['Accept-Language' => $locale]);
    $search = fn (string $uri, array $ownerListing = []): Closure => function (string $driver) use ($uri, $ownerListing, $get): TestResponse {
        if ($driver === 'native') {
            NativeListings::publish($ownerListing);
        }

        return $get($uri)($driver);
    };
    $post = fn (string $uri, string $locale = 'ru'): Closure => fn (string $driver): TestResponse => test()->postJson($uri, [], ['Accept-Language' => $locale]);
    $listings = ['source.listings.feed', 'source.listings.count', 'source.listings.new', 'source.listings.flow', 'source.listings.map', 'source.listings.card'];
    $samples = [];

    foreach (['ru', 'uz', 'en'] as $locale) {
        $samples["reference {$locale}"] = [['source.reference'], $get('/api/v1/reference', $locale), 200, false];
        $samples["cities {$locale}"] = [['source.cities'], $get('/api/v1/cities', $locale), 200, false];
    }

    $samples['feed, default search'] = [$listings, $search('/api/v1/listings?'.PARITY_SEARCH), 200, false];
    $samples['feed, page 2'] = [$listings, function (string $driver): TestResponse {
        if ($driver === 'native') {
            for ($i = 0; $i < 6; $i++) {
                NativeListings::publish();
            }
        }

        $cursor = test()->getJson('/api/v1/listings?'.PARITY_SEARCH.'&limit=5')->assertOk()->json('meta.next_cursor');
        expect($cursor)->toBeString();

        $response = test()->getJson('/api/v1/listings?'.PARITY_SEARCH.'&limit=5&cursor='.urlencode((string) $cursor));

        if ($driver === 'native') {
            $response->assertJsonCount(1, 'data');
        }

        return $response;
    }, 200, false];
    $samples['feed, an empty result'] = [$listings, function (string $driver): TestResponse {
        LegacyListingsHttp::answer(fn ($request): mixed => LegacyListingsHttp::path($request) === '/api/feed'
            ? Http::response(LegacyFixtures::golden('feed.empty'))
            : null);

        if ($driver === 'native') {
            NativeListings::publish();
        }

        return test()->getJson('/api/v1/listings?'.PARITY_SEARCH.'&price_max=1');
    }, 200, false];
    $samples['mixed feed with owner listings'] = [$listings, function (string $driver): TestResponse {
        NativeListings::publish();
        NativeListings::publish();
        $response = test()->getJson('/api/v1/listings?'.PARITY_SEARCH);

        if ($driver === 'legacy') {
            expect(collect($response->json('data'))->pluck('origin')->unique()->sort()->values()->all())->toBe(['legacy', 'native']);
        }

        return $response;
    }, 200, false];

    foreach (['count', 'flow', 'map'] as $method) {
        $samples["{$method}, default search"] = [$listings, $search("/api/v1/listings/{$method}?".PARITY_SEARCH), 200, false];
    }

    $narrowListing = ['rooms' => 1, 'price' => 250, 'price_usd' => 250];
    $samples['count, a narrow search'] = [$listings, $search('/api/v1/listings/count?'.PARITY_NARROW, $narrowListing), 200, false];
    $samples['map, a narrow search'] = [$listings, $search('/api/v1/listings/map?'.PARITY_NARROW, $narrowListing), 200, false];
    $samples['flow, a narrow search with widen options'] = [$listings, function (string $driver): TestResponse {
        $response = test()->getJson('/api/v1/listings/flow?'.PARITY_NARROW);

        // An empty list fits any list in `JsonShape`: the options must be there to have their shape compared.
        expect($response->json('data.options'))->not->toBeEmpty();

        return $response;
    }, 200, false];

    $samples['mixed map with owner listings'] = [$listings, function (string $driver): TestResponse {
        NativeListings::publish();

        return test()->getJson('/api/v1/listings/map?'.PARITY_SEARCH);
    }, 200, false];

    $since = fn (string $query, int $since, array $ownerListing = []): Closure => function (string $driver) use ($query, $since, $ownerListing): TestResponse {
        if ($driver === 'native') {
            NativeListings::publish($ownerListing);
        }

        return test()->getJson("/api/v1/listings/new?{$query}&since={$since}");
    };
    $samples['new, since a day ago'] = [$listings, $since(PARITY_SEARCH, Date::parse('2026-11-26 09:00:00')->getTimestamp()), 200, false];
    $samples['new, a narrow search'] = [$listings, $since(PARITY_NARROW, Date::parse('2026-11-26 09:00:00')->getTimestamp(), $narrowListing), 200, false];
    $samples['new, since in the future'] = [$listings, $since(PARITY_SEARCH, Date::parse('2026-11-28 09:00:00')->getTimestamp()), 200, false];

    foreach ([100001 => 'rent, apartment', 100002 => 'rent, house, link only', 100004 => 'rent, commercial', 100005 => 'daily, apartment', 100009 => 'sale, house', 100011 => 'sale, land', 100014 => 'minimal', 100024 => 'no phone'] as $number => $name) {
        $samples["card {$number} ({$name})"] = [$listings, $get("/api/v1/listings/{$number}"), 200, true];
    }

    $samples['card, preview=1'] = [$listings, $get('/api/v1/listings/100001?preview=1'), 200, true];
    $samples['card, a merged number'] = [$listings, $get('/api/v1/listings/100016'), 200, true];
    $samples['card, an unknown number'] = [$listings, $get('/api/v1/listings/999404'), 404, false];
    $samples['card, en'] = [$listings, $get('/api/v1/listings/100001', 'en'), 200, true];

    $contact = ['source.listings.contact', ...$listings];
    $samples['contact, a listing with a phone'] = [$contact, $post('/api/v1/listings/100001/contact'), 200, false];
    $samples['contact, link only'] = [$contact, $post('/api/v1/listings/100002/contact'), 200, false];

    $translation = ['source.listings.translation', ...$listings];
    $samples['translation, uz'] = [$translation, $post('/api/v1/listings/100001/translation', 'uz'), 200, true];
    $samples['translation, en'] = [$translation, $post('/api/v1/listings/100001/translation', 'en'), 200, true];

    return $samples;
}

dataset('parity samples', function (): Generator {
    foreach (paritySamples() as $name => $sample) {
        yield $name => [...$sample, $name];
    }
});

it('answers every supported sample with the same status and shape on every bound driver', function (array $features, Closure $request, int $status, bool $phoneFree, string $name): void {
    $drivers = app(SourceManager::class)->boundDrivers($features[0]);
    expect($drivers)->toContain('stub', 'legacy');

    if (str_starts_with($features[0], 'source.listings.')) {
        expect($drivers)->toContain('native');
    }

    $shapes = [];

    foreach ($drivers as $driver) {
        if ($driver === 'native' && in_array($name, PARITY_NATIVE_UNSUPPORTED_SAMPLES, true)) {
            continue;
        }

        parityUse($features, $driver);
        /** @var TestResponse $response */
        $response = $request($driver);
        $response->assertStatus($status);

        if ($status < 300) {
            $response->assertJsonPath('meta.source', $driver);
        }

        if ($phoneFree) {
            $body = (string) $response->getContent();

            foreach (parityRawPhones() as $form) {
                expect(str_contains($body, $form))->toBeFalse("{$driver} answered the raw phone form «{$form}»");
            }
        }

        $data = $status < 300 ? $response->json('data') : $response->json();

        if ($features === ['source.cities'] && in_array('native', $drivers, true)) {
            $data = array_map(fn (array $city): array => array_diff_key($city, [PARITY_NATIVE_LACKS => true]), $data);
        }

        $shapes[$driver] = parityShape(JsonShape::of($data));
    }

    $first = array_key_first($shapes);

    foreach ($shapes as $driver => $shape) {
        JsonShape::assertSame($shapes[$first], $shape);
        JsonShape::assertSame($shape, $shapes[$first]);
    }
})->with('parity samples');

it('answers a new-since count in the future with 0 without asking legacy', function (): void {
    parityUse(['source.listings.new'], 'legacy');
    $since = Date::parse('2026-11-28 09:00:00')->getTimestamp();

    test()->getJson('/api/v1/listings/new?'.PARITY_SEARCH."&since={$since}")
        ->assertOk()
        ->assertJsonPath('meta.source', 'legacy')
        ->assertJsonPath('data.count', 0);

    expect(LegacyListingsHttp::sent('/api/feed/new'))->toBe([]);
});

it('finds the raw phone forms it looks for in the fixtures', function (): void {
    // The fields, and the numbers that live only inside texts: an owner description of `listing.no_phone`, the second
    // number of a catalogue text and an owner description of the catalogue.
    expect(parityRawPhones())->toContain('+998001234567', '00 123 45 67', '+998000000067', '00 765 43 21', '00 000 00 99', '90 123 45 67');
});

/**
 * Which leaf paths of an answer carry a value (`true`) or only `null` and empty lists (`false`); list items collapse
 * into `*`.
 *
 * @param  array<string, bool>  $paths
 */
function parityFilled(mixed $value, string $at, array &$paths): void
{
    if (is_array($value) && $value !== []) {
        foreach ($value as $key => $item) {
            parityFilled($item, array_is_list($value) ? "{$at}.*" : "{$at}.{$key}", $paths);
        }

        $paths[$at] = true;

        return;
    }

    $paths[$at] = ($paths[$at] ?? false) || ($value !== null && $value !== []);
}

/*
 * `JsonShape` lets `null` and an empty list fit anything, so a translator that always wrote `null` into a field would
 * keep the shapes equal. Across all samples of a method, a field one driver fills and the other never fills must be a
 * known gap: legacy's feed items carry no deal, type or source reference and its cards no type (WP-42,
 * `LegacyFixtures::PREVIEW_GAPS` and `CARD_GAPS`); the legacy-only ones are fields the stub catalogue does not fill.
 * The samples of a page mixed with owner listings count apart (`mixed`) and run last, so owner items cannot hide a
 * legacy gap of another method; the card's preview counts apart from the full card.
 */
const PARITY_GAPS = [
    'feed' => [
        'stub only' => ['.*.deal', '.*.source_ref', '.*.type'],
        'legacy only' => ['.*.place', '.*.price.kind'],
    ],
    'mixed' => [
        'stub only' => ['.*.source_ref'],
        'legacy only' => ['.*.place'],
    ],
    'flow' => [
        'stub only' => [],
        'legacy only' => ['.options.*.filters.zones'],
    ],
    'preview' => [
        'stub only' => ['.type'],
        'legacy only' => [],
    ],
    'card' => [
        'stub only' => ['.type'],
        'legacy only' => [
            '.comparison.near_class', '.comparison.note', '.comparison.place_value', '.comparison.radius_km', '.nearby.*.note',
            '.offers.*.url', '.owner.description', '.owner.response_minutes', '.price_history.*.text', '.status_text',
        ],
    ],
];

it('fills on each driver every field the other fills, across the samples of a method, but the known gaps', function (): void {
    $filled = [];

    // The samples that publish owner listings run last: the database is not reset between samples, and an owner item
    // under the legacy driver fills fields that legacy items leave empty.
    $samples = paritySamples();
    uksort($samples, fn (string $a, string $b): int => (int) str_starts_with($a, 'mixed') <=> (int) str_starts_with($b, 'mixed'));

    foreach ($samples as $name => [$features, $request, $status]) {
        if ($status >= 300) {
            continue;
        }

        $method = str_contains($name, 'preview') ? 'preview' : (string) strtok($name, ' ,');

        foreach (['stub', 'legacy'] as $driver) {
            LegacyListingsHttp::answer(null);
            parityUse($features, $driver);
            $filled[$method][$driver] ??= [];
            parityFilled($request($driver)->assertStatus($status)->json('data'), '', $filled[$method][$driver]);
        }
    }

    $oneSided = [];

    foreach ($filled as $method => $drivers) {
        foreach (['stub only' => ['stub', 'legacy'], 'legacy only' => ['legacy', 'stub']] as $side => [$has, $lacks]) {
            $paths = array_keys(array_filter($drivers[$has], fn (bool $value, string $path): bool => $value && ($drivers[$lacks][$path] ?? null) === false, ARRAY_FILTER_USE_BOTH));
            sort($paths);
            $oneSided[$method][$side] = $paths;
        }
    }

    foreach ($oneSided as $method => $sides) {
        expect($sides)->toBe(PARITY_GAPS[$method] ?? ['stub only' => [], 'legacy only' => []], $method);
    }
});
