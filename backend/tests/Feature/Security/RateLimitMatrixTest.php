<?php

use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Models\Source;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * WP-70, "Tests" row 3 (SEC-REQ-027; `docs/security/rate-limits.md`): the limiters of `/api/v1` whose limit no case of
 * `tests/Feature/Api/V1/RateLimitTest.php` crosses. Most of them have their value in code, not in
 * `config/rate_limits.php`, so each case sends the documented number of requests, on a frozen clock with the array
 * cache of the suite: the last allowed one passes, the next is the `429` envelope with `Retry-After`, another user is
 * not affected. The coverage case walks the routes of `/api/v1` and fails on a named limiter with a case in neither
 * file.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->freezeTime();
    config(['sources.native_stubs' => false, 'owner.enabled' => true, 'owner.allowed_ids' => []]);
});

/**
 * The limiters crossed by the table case, by title: the limiter, the documented count and period in seconds, the
 * method, the address (`{id}` is a published listing of the caller), the body and the answer below the limit.
 *
 * @return array<string, array{0: string, 1: int, 2: int, 3: string, 4: string, 5: array<string, mixed>, 6: int}>
 */
function limitMatrixRows(): array
{
    return [
        'uploads' => ['uploads', 30, 60, 'POST', 'media/presign', [], 422],
        'owner-writes' => ['owner-writes', 60, 60, 'PUT', 'owner/waitlist', [], 204],
        'owner-publish, publish' => ['owner-publish', 10, 3600, 'POST', 'owner/listings/{id}/publish', [], 200],
        'owner-publish, the phone request' => ['owner-publish', 10, 3600, 'POST', 'owner/listings/{id}/phone-request', [], 200],
        'owner-place' => ['owner-place', 60, 60, 'GET', 'owner/place?lat=41.28512&lon=69.20345', [], 200],
        'owner-demand' => ['owner-demand', 30, 60, 'GET', 'owner/demand?city=tashkent', [], 200],
    ];
}

/**
 * Where each named limiter of `/api/v1` is crossed: `row` for one of `limitMatrixRows()`, else the text that opens its
 * case in this file or in `RateLimitTest`. The limiter `intake` has a case too, although no route uses it yet (ADR-0009).
 *
 * @return array<string, string>
 */
function limitMatrixCoverage(): array
{
    return [
        ...array_fill_keys(array_column(limitMatrixRows(), 0), 'row'),
        'v1-card-sample' => "it('limits v1-card-sample to one in 30 seconds",
        'intake' => "it('limits intake to 600 a minute per collector",
        'v1-auth' => "'v1-auth, per address' => ['auth.per_address'",
        'v1-no-access' => "'v1-no-access, per address' => ['no_access.per_address'",
        'v1-public' => "'v1-public' => ['public.per_minute'",
        'v1-me' => "'v1-me' => ['me.per_minute'",
        'v1-reads' => "'v1-reads' => ['reads.per_minute'",
        'v1-listing' => "'v1-listing' => ['listing.per_minute'",
        'v1-contact' => "'v1-contact' => ['contact.per_hour'",
        'v1-share' => "'v1-share' => ['share.per_hour'",
        'v1-lists' => "'v1-lists' => ['lists.per_minute'",
        'v1-reports' => "'v1-reports' => ['reports.per_day'",
        'v1-radars' => "'v1-radars' => ['radars.per_minute'",
        'v1-media' => "'v1-media' => ['media.per_minute'",
        'v1-events' => "it('drops the events over the limit with 204, without reading them'",
    ];
}

/**
 * The limiter names of a route: the first parameter of every `ThrottleRequests` middleware, or of a subclass.
 *
 * @return list<string>
 */
function limitMatrixLimitersOf(Route $route): array
{
    $names = [];

    foreach (Router::gatherRouteMiddleware($route) as $middleware) {
        [$class, $parameters] = array_pad(explode(':', is_string($middleware) ? $middleware : '', 2), 2, '');

        if (is_a($class, ThrottleRequests::class, true)) {
            $names[] = explode(',', $parameters)[0];
        }
    }

    return $names;
}

/** @return list<string> every limiter on a route under `/api/v1`, sorted */
function limitMatrixNamesInUse(): array
{
    $names = [];

    foreach (Router::getRoutes()->getRoutes() as $route) {
        if ($route instanceof Route && str_starts_with($route->uri(), 'api/v1/')) {
            $names = [...$names, ...limitMatrixLimitersOf($route)];
        }
    }

    $names = array_values(array_unique($names));
    sort($names);

    return $names;
}

/** Signs a HOMI user in for the next requests (a new one unless given), with every ability the rows need. */
function limitMatrixUser(?User $user = null): User
{
    app('auth')->forgetGuards();
    $user ??= User::factory()->telegram()->create();
    Sanctum::actingAs($user, ['app:read', 'app:write', 'media:write']);

    return $user;
}

/**
 * Signs the user in (a new one unless given) and gives the address of the row for him, `{id}` being a published
 * listing of his with a photo, which a repeated publish answers unchanged.
 */
function limitMatrixUriOf(string $path, ?User $user = null): string
{
    $user = limitMatrixUser($user);

    if (! str_contains($path, '{id}')) {
        return '/api/v1/'.$path;
    }

    $listing = OwnerListing::factory()->for($user)->active()->withPhone()->create();
    OwnerListingPhoto::factory()->for($listing, 'listing')->create();

    return '/api/v1/'.str_replace('{id}', $listing->id, $path);
}

/** The documented refusal: the `429` envelope without a `reason`, and the seconds to wait. */
function assertLimitMatrixRefused(TestResponse $response, int $retryAfter): void
{
    $response->assertTooManyRequests()
        ->assertHeader('Retry-After', (string) $retryAfter)
        ->assertExactJson(['success' => false, 'message' => 'Too Many Attempts.', 'code' => 'rate_limited']);
}

it('lets the last allowed request pass, refuses the next, and leaves another user alone', function (string $limiter, int $count, int $period, string $method, string $path, array $body, int $answered): void {
    $first = limitMatrixUser();
    $uri = limitMatrixUriOf($path, $first);

    foreach (range(1, $count) as $attempt) {
        $response = $this->json($method, $uri, $body)->assertStatus($answered);
    }

    $response->assertHeader('X-RateLimit-Limit', (string) $count)->assertHeader('X-RateLimit-Remaining', '0');
    expect(limitMatrixLimitersOf(Router::current()))->toContain($limiter);
    assertLimitMatrixRefused($this->json($method, $uri, $body), $period);

    $this->json($method, limitMatrixUriOf($path), $body)->assertStatus($answered);

    limitMatrixUser($first);
    $this->travel($period - 1)->seconds();
    assertLimitMatrixRefused($this->json($method, $uri, $body), 1);

    $this->travel(1)->seconds();
    $this->json($method, $uri, $body)->assertStatus($answered);
})->with(limitMatrixRows());

it('counts owner-publish per route: publish used up leaves the phone request its own ten, and the other way round', function (string $used, string $free): void {
    $base = preg_replace('#/publish$#', '', limitMatrixUriOf('owner/listings/{id}/publish'));

    foreach (range(1, 10) as $attempt) {
        $this->postJson("{$base}/{$used}")->assertOk();
    }

    assertLimitMatrixRefused($this->postJson("{$base}/{$used}"), 3600);

    foreach (range(1, 10) as $attempt) {
        $this->postJson("{$base}/{$free}")->assertOk();
    }

    assertLimitMatrixRefused($this->postJson("{$base}/{$free}"), 3600);
})->with([
    'publish first' => ['publish', 'phone-request'],
    'the phone request first' => ['phone-request', 'publish'],
]);

it('counts the media writes and the owner\'s photo upload in one bucket', function (): void {
    $photos = limitMatrixUriOf('owner/listings/{id}/photos');

    foreach (range(1, 29) as $attempt) {
        $this->postJson('/api/v1/media/presign')->assertUnprocessable();
    }

    $this->postJson($photos)->assertUnprocessable();

    assertLimitMatrixRefused($this->postJson($photos), 60);
    assertLimitMatrixRefused($this->postJson('/api/v1/media/presign'), 60);
    assertLimitMatrixRefused($this->postJson('/api/v1/media/register'), 60);
});

it('counts the owner writes of every route in one bucket', function (): void {
    $listing = limitMatrixUriOf('owner/listings/{id}');

    foreach (range(1, 60) as $attempt) {
        $this->putJson('/api/v1/owner/waitlist')->assertNoContent();
    }

    assertLimitMatrixRefused($this->patchJson($listing, ['rooms' => 3]), 60);
    assertLimitMatrixRefused($this->postJson("{$listing}/publish"), 60);
    expect(OwnerListing::query()->sole()->rooms)->toBe(2);
});

it('limits v1-card-sample to one in 30 seconds and ten a day, per user', function (): void {
    $sample = fn (): TestResponse => $this->postJson('/api/v1/settings/card-sample');
    $first = limitMatrixUser();

    $sample()->assertOk()->assertJsonPath('data.sent', false);
    expect(limitMatrixLimitersOf(Router::current()))->toBe(['v1-card-sample']);
    assertLimitMatrixRefused($sample(), 30);

    limitMatrixUser();
    $sample()->assertOk();
    limitMatrixUser($first);

    $this->travel(29)->seconds();
    assertLimitMatrixRefused($sample(), 1);
    $this->travel(1)->seconds();
    $sample()->assertOk();

    foreach (range(3, 10) as $tap) {
        $this->travel(30)->seconds();
        $sample()->assertOk();
    }

    $this->travel(30)->seconds();
    assertLimitMatrixRefused($sample(), 86_400 - 10 * 30);

    limitMatrixUser();
    $sample()->assertOk();
});

it('limits intake to 600 a minute per collector, on a route of the test: no route uses it yet', function (): void {
    Router::middleware(['api', 'auth:sanctum', 'throttle:intake'])->post('api/v1/_test/intake', fn (): array => ['ok' => true]);
    [$first, $second] = Source::factory()->count(2)->create()
        ->map(fn (Source $source): string => $source->createToken('collector', ['intake:write'])->plainTextToken)->all();
    $push = function (string $token): TestResponse {
        app('auth')->forgetGuards();

        return $this->postJson('/api/v1/_test/intake', [], ['Authorization' => 'Bearer '.$token]);
    };

    foreach (range(1, 600) as $attempt) {
        $response = $push($first)->assertOk();
    }

    $response->assertHeader('X-RateLimit-Limit', '600')->assertHeader('X-RateLimit-Remaining', '0');
    assertLimitMatrixRefused($push($first), 60);
    $push($second)->assertOk();
});

it('keys intake by the collector\'s class and id, so a user with the same id has a bucket of his own', function (): void {
    $source = Source::factory()->create();
    $user = User::factory()->create(['id' => $source->id + 1000]);
    $limitFor = function (Source|User $actor): Limit {
        $request = Request::create('/api/v1/intake', 'POST');
        $request->setUserResolver(fn (): Source|User => $actor);

        return RateLimiter::limiter('intake')($request);
    };

    expect($limitFor($source))->key->toBe(Source::class.':'.$source->id)->maxAttempts->toBe(600)->decaySeconds->toBe(60)
        ->and($limitFor($user)->key)->toBe('user:'.$user->id);
});

it('has a case for every limiter in use on /api/v1, here or in RateLimitTest', function (): void {
    $coverage = limitMatrixCoverage();
    $names = limitMatrixNamesInUse();
    $cases = file_get_contents(__FILE__).file_get_contents(base_path('tests/Feature/Api/V1/RateLimitTest.php'));

    expect(array_values(array_diff($names, array_keys($coverage))))->toBe([])
        ->and(array_values(array_diff(array_keys($coverage), $names, ['intake'])))->toBe([]);

    foreach ($coverage as $limiter => $case) {
        expect(RateLimiter::limiter($limiter))->not->toBeNull("The limiter {$limiter} is not defined.")
            ->and($case === 'row' || preg_match('/^\s*'.preg_quote($case, '/').'/m', $cases) === 1)->toBeTrue("{$limiter} points at a case that is gone.");
    }
});

it('fails the coverage on a route whose limiter has no case', function (string $throttle, string $name): void {
    Router::middleware(['api', $throttle])->get('api/v1/_test/limit-probe', fn (): string => 'probe');

    expect(array_values(array_diff(limitMatrixNamesInUse(), array_keys(limitMatrixCoverage()))))->toBe([$name]);
})->with([
    'a new named limiter' => ['throttle:limit-probe', 'limit-probe'],
    'a count written on the route' => ['throttle:7,1', '7'],
    'the class name' => [ThrottleRequests::class.':limit-probe', 'limit-probe'],
]);
