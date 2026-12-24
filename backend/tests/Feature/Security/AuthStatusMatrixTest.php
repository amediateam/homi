<?php

use App\Models\Source;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Identity\TokenIssuer;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;

/*
 * WP-70, "Tests" row 1 (SEC-REQ-004, SEC-REQ-005; ADR-0003, `docs/api/README.md` "Error codes"): the documented
 * status, `code` and envelope for every state of a bearer token, on one route of each group of `routes/api.php` —
 * public, `app:read`, `app:write` and `media:write`.
 *
 * The tokens are rows of `personal_access_tokens`, read by Sanctum from the `Authorization` header, never
 * `Sanctum::actingAs()`: that signs a user in past the expiry and the revocation. The Mini App's tokens come from
 * `TokenIssuer`; no sign-in issues `media:write`, so those are made as `intake:token` would. Each case sends one bearer
 * request, so no guard remembers the user of an earlier one, and `authMatrixControl()` proves the token good before it
 * is broken.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->freezeTime();
    $this->user = User::factory()->telegram()->create();
});

/**
 * One route of each group: its method, address, body and the answer to a good token. The media route is reached without
 * a body, so a good token meets the validation behind the ability.
 *
 * @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: int}>
 */
function authMatrixBearerRoutes(): array
{
    return [
        'app:read' => ['GET', '/api/v1/me', [], 200],
        'app:write' => ['PATCH', '/api/v1/settings', ['currency' => 'UZS'], 200],
        'media:write' => ['POST', '/api/v1/media/presign', [], 422],
    ];
}

/** A token of the user that opens the group: of `TokenIssuer` for the app, with its lifetime for the media. */
function authMatrixToken(string $group, User $user): NewAccessToken
{
    return $group === 'media:write'
        ? $user->createToken('media', ['media:write'], now()->addMinutes(config('access.token_ttl_minutes')))
        : app(TokenIssuer::class)->issue($user);
}

/** The request of the group with the given `Authorization` header, or with none. */
function authMatrixCall(string $group, ?string $authorization): TestResponse
{
    [$method, $uri, $body] = authMatrixBearerRoutes()[$group];

    app('auth')->forgetGuards();

    return test()->json($method, $uri, $body, $authorization === null ? [] : ['Authorization' => $authorization]);
}

/** The token opens the route of its group; what the call wrote is taken back. */
function authMatrixControl(string $group, NewAccessToken $token): void
{
    authMatrixCall($group, 'Bearer '.$token->plainTextToken)->assertStatus(authMatrixBearerRoutes()[$group][3]);
    UserSetting::query()->delete();
}

/** The `401` of `docs/api/README.md`, whatever is wrong with the token, and nothing written. */
function assertAuthMatrixUnauthenticated(TestResponse $response): void
{
    $response->assertUnauthorized()
        ->assertExactJson(['success' => false, 'message' => 'Unauthenticated.', 'code' => 'unauthenticated']);

    expect(UserSetting::query()->count())->toBe(0);
}

/** The `403` of a token without the ability, and nothing written. */
function assertAuthMatrixForbidden(TestResponse $response): void
{
    $response->assertForbidden()
        ->assertExactJson(['success' => false, 'message' => 'Invalid ability provided.', 'code' => 'forbidden']);

    expect(UserSetting::query()->count())->toBe(0);
}

it('opens the route of the group to a good token', function (string $group): void {
    [, , , $status] = authMatrixBearerRoutes()[$group];

    $response = authMatrixCall($group, 'Bearer '.authMatrixToken($group, $this->user)->plainTextToken)->assertStatus($status);

    if ($group === 'media:write') {
        $response->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(['mime']);
    } else {
        $response->assertJsonPath('success', true);
    }

    expect(UserSetting::query()->where('currency', 'UZS')->count())->toBe($group === 'app:write' ? 1 : 0);
})->with(fn (): array => array_keys(authMatrixBearerRoutes()));

it('answers 401 without a token', function (string $group): void {
    assertAuthMatrixUnauthenticated(authMatrixCall($group, null));
})->with(fn (): array => array_keys(authMatrixBearerRoutes()));

it('answers 401 to a malformed token', function (string $group, Closure $header): void {
    $token = authMatrixToken($group, $this->user);
    authMatrixControl($group, $token);

    assertAuthMatrixUnauthenticated(authMatrixCall($group, $header($token)));
})->with(fn (): array => array_keys(authMatrixBearerRoutes()))->with([
    'an empty value' => [fn (NewAccessToken $token): string => 'Bearer '],
    'no token at all' => [fn (NewAccessToken $token): string => 'Bearer '.str_repeat('x', 48)],
    'an id that is no number' => [fn (NewAccessToken $token): string => 'Bearer one|'.explode('|', $token->plainTextToken)[1]],
    'an id without its secret' => [fn (NewAccessToken $token): string => 'Bearer '.$token->accessToken->id.'|'],
    'a known id with another secret' => [fn (NewAccessToken $token): string => 'Bearer '.$token->accessToken->id.'|'.str_repeat('x', 48)],
    'an unknown id with a known secret' => [fn (NewAccessToken $token): string => 'Bearer '.($token->accessToken->id + 1).'|'.explode('|', $token->plainTextToken)[1]],
    'the stored hash instead of the secret' => [fn (NewAccessToken $token): string => 'Bearer '.$token->accessToken->id.'|'.$token->accessToken->token],
    'another scheme' => [fn (NewAccessToken $token): string => 'Basic '.$token->plainTextToken],
]);

it('answers 401 to an expired token, from the end of its lifetime on', function (string $group): void {
    $token = authMatrixToken($group, $this->user);

    $this->travel(config('access.token_ttl_minutes') * 60 - 1)->seconds();
    authMatrixControl($group, $token);

    $this->travel(2)->seconds();
    assertAuthMatrixUnauthenticated(authMatrixCall($group, 'Bearer '.$token->plainTextToken));
})->with(fn (): array => array_keys(authMatrixBearerRoutes()));

it('answers 401 to a revoked token, and leaves the other tokens of the user alone', function (string $group): void {
    $token = authMatrixToken($group, $this->user);
    $other = authMatrixToken($group, $this->user);
    authMatrixControl($group, $token);

    $token->accessToken->delete();

    assertAuthMatrixUnauthenticated(authMatrixCall($group, 'Bearer '.$token->plainTextToken));
    authMatrixControl($group, $other);
})->with(fn (): array => array_keys(authMatrixBearerRoutes()));

it('answers 401 to the token that a sixth sign-in revoked', function (string $group): void {
    $token = authMatrixToken($group, $this->user);
    authMatrixControl($group, $token);

    foreach (range(1, config('access.max_tokens')) as $signIn) {
        app(TokenIssuer::class)->issue($this->user);
    }

    assertAuthMatrixUnauthenticated(authMatrixCall($group, 'Bearer '.$token->plainTextToken));
})->with(['app:read', 'app:write']);

it('answers 403 forbidden to a token without the ability of the group', function (string $group, array $abilities): void {
    $token = $this->user->createToken('other', $abilities, now()->addDay());

    assertAuthMatrixForbidden(authMatrixCall($group, 'Bearer '.$token->plainTextToken));
})->with([
    'app:read, a token that only writes' => ['app:read', ['app:write']],
    'app:read, a media token' => ['app:read', ['media:write']],
    'app:write, a token that only reads' => ['app:write', ['app:read']],
    'app:write, a media token' => ['app:write', ['media:write']],
    'media:write, the abilities of the Mini App' => ['media:write', TokenIssuer::ABILITIES],
    'media:write, a token without abilities' => ['media:write', []],
]);

it('answers 403 forbidden to the token of an intake collector on every user route', function (string $group): void {
    $token = Source::factory()->create()->createToken('collector', ['intake:write']);

    assertAuthMatrixForbidden(authMatrixCall($group, 'Bearer '.$token->plainTextToken));
})->with(fn (): array => array_keys(authMatrixBearerRoutes()));

it('answers 403 forbidden to a collector whose token was given the abilities of the app by mistake', function (): void {
    $token = Source::factory()->create()->createToken('collector', ['intake:write', ...TokenIssuer::ABILITIES]);

    authMatrixCall('app:read', 'Bearer '.$token->plainTextToken)->assertForbidden()
        ->assertExactJson(['success' => false, 'message' => 'This method is for users of the app.', 'code' => 'forbidden']);
});

it('answers a public route alike in every state of the token', function (Closure $header): void {
    $expected = $this->getJson('/api/v1/cities')->assertOk()->json();
    $authorization = $header($this->user);
    app('auth')->forgetGuards();

    expect($this->getJson('/api/v1/cities', ['Authorization' => $authorization])->assertOk()->json())->toBe($expected)
        ->and($expected['success'])->toBeTrue();
})->with([
    'good' => [fn (User $user): string => 'Bearer '.authMatrixToken('app:read', $user)->plainTextToken],
    'malformed' => [fn (User $user): string => 'Bearer '.str_repeat('x', 48)],
    'expired' => [fn (User $user): string => 'Bearer '.$user->createToken('miniapp', TokenIssuer::ABILITIES, now()->subMinute())->plainTextToken],
    'revoked' => [function (User $user): string {
        $token = authMatrixToken('app:read', $user);
        $token->accessToken->delete();

        return PersonalAccessToken::query()->count() === 0 ? 'Bearer '.$token->plainTextToken : throw new RuntimeException('The token is not revoked.');
    }],
    'without the ability' => [fn (User $user): string => 'Bearer '.$user->createToken('other', ['media:write'])->plainTextToken],
    'a collector' => [fn (User $user): string => 'Bearer '.Source::factory()->create()->createToken('collector', ['intake:write'])->plainTextToken],
]);
