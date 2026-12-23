<?php

use App\Models\AccessGrant;
use App\Models\ActionLogEntry;
use App\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\Watchers\RequestWatcher;
use Tests\Support\InitDataSigner;

/**
 * `POST /api/v1/no-access` (WP-90, DEC-118): the no-access screen's report, verified by the launch value instead of a
 * token. Values are signed by `InitDataSigner` on a frozen clock; the test environment's access mode is `open`, so a
 * refusal is set up per test.
 */
beforeEach(function (): void {
    Date::setTestNow('2026-12-04 09:00:00');
});

/** A launch value of the test user signed at the frozen time; `$overrides` as in `InitDataSigner::fields()`. */
function noAccessLaunch(array $overrides = []): string
{
    return InitDataSigner::valid(now()->getTimestamp(), $overrides);
}

/** @param  array<string, mixed>  $body */
function postNoAccess(array $body, array $headers = []): TestResponse
{
    return test()->postJson('/api/v1/no-access', $body, $headers);
}

/** @return array<string, mixed> a report of the test user's launch; `$override` replaces its keys */
function noAccessBody(array $override = []): array
{
    return [...['init_data' => noAccessLaunch(), 'action' => 'shown', 'reason' => 'private', 'source' => 'share'], ...$override];
}

/** The test user, refused by the private mode. */
function refusedUser(): User
{
    config(['access.mode' => 'private']);

    return User::factory()->telegram()->create(['telegram_user_id' => InitDataSigner::TELEGRAM_USER_ID]);
}

it('writes one no_access row with the action, the reason and the source, and answers 204 with no body', function (string $action, string $reason, ?string $source): void {
    $user = refusedUser();

    $response = postNoAccess(noAccessBody(['action' => $action, 'reason' => $reason, 'source' => $source]))->assertNoContent();

    $row = ActionLogEntry::query()->sole();
    expect($response->getContent())->toBe('')
        ->and([$row->user_id, $row->channel, $row->name])->toBe([$user->id, 'app', 'no_access'])
        ->and($row->props)->toEqual(array_filter(['action' => $action, 'reason' => $reason, 'source' => $source], fn (?string $value): bool => $value !== null));
})->with([
    'shown' => ['shown', 'private', 'share'],
    'to_bot' => ['to_bot', 'private', 'web'],
    'back' => ['back', 'join', 'seo'],
    'post' => ['post', 'private', 'fb12'],
    'support' => ['support', 'private', null],
    'a link from the bot' => ['post', 'private', 'share_bot'],
    'invite' => ['shown', 'invite', 'share'],
    'full' => ['shown', 'full', 'share'],
    'blocked, with the raw source' => ['shown', 'blocked', 'fb12'],
    'join' => ['shown', 'join', 'share'],
    'paused, with the raw source' => ['support', 'paused', 'share'],
]);

it('takes a report without the source key', function (): void {
    refusedUser();

    postNoAccess(['init_data' => noAccessLaunch(), 'action' => 'to_bot', 'reason' => 'private'])->assertNoContent();

    expect(ActionLogEntry::query()->sole()->props)->toEqual(['action' => 'to_bot', 'reason' => 'private']);
});

it('records a blocked user and any user during the pause', function (array $access, bool $blocked): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => InitDataSigner::TELEGRAM_USER_ID]);
    config(['access' => [...config('access'), ...$access]]);

    if ($blocked) {
        AccessGrant::factory()->for($user)->blocked()->create();
    }

    postNoAccess(noAccessBody(['reason' => $blocked ? 'blocked' : 'paused']))->assertNoContent();

    expect(ActionLogEntry::query()->count())->toBe(1);
})->with([
    'blocked' => [[], true],
    'paused' => [['paused' => true], false],
]);

it('needs no token and ignores a bearer one', function (): void {
    $user = refusedUser();
    $other = User::factory()->create();
    $token = $other->createToken('miniapp', ['app:read', 'app:write'])->plainTextToken;

    postNoAccess(noAccessBody(), ['Authorization' => 'Bearer '.$token])->assertNoContent();

    expect(ActionLogEntry::query()->sole()->user_id)->toBe($user->id);
});

it('answers 204 for a user that does not exist, writes nothing and creates no user', function (): void {
    config(['access.mode' => 'private']);

    postNoAccess(noAccessBody())->assertNoContent();

    expect(User::query()->count())->toBe(0)
        ->and(ActionLogEntry::query()->count())->toBe(0);
});

it('answers 204 for a user whom the gate grants and writes nothing, nor takes a seat', function (array $access): void {
    config(['access' => [...config('access'), ...$access]]);
    $user = User::factory()->telegram()->create(['telegram_user_id' => InitDataSigner::TELEGRAM_USER_ID]);

    postNoAccess(noAccessBody(['reason' => 'blocked']))->assertNoContent();

    expect(ActionLogEntry::query()->count())->toBe(0)
        ->and(AccessGrant::query()->whereBelongsTo($user)->count())->toBe(0);
})->with([
    'open' => [[]],
    'open with a free seat' => [['max_seats' => 5]],
    'an owner in private mode' => [['mode' => 'private', 'owner_telegram_ids' => [InitDataSigner::TELEGRAM_USER_ID]]],
]);

it('refuses a value that is not signed by this bot with 401 invalid_init_data and an old one with 401 auth_expired', function (Closure $value, string $code): void {
    refusedUser();

    postNoAccess(noAccessBody(['init_data' => $value()]))->assertUnauthorized()->assertJsonPath('code', $code);

    expect(ActionLogEntry::query()->count())->toBe(0);
})->with([
    'forged' => [fn (): string => InitDataSigner::tamper(noAccessLaunch(), 'auth_date', (string) (now()->getTimestamp() - 1)), 'invalid_init_data'],
    'another bot' => [fn (): string => InitDataSigner::sign(InitDataSigner::fields(now()->getTimestamp()), '987654321:TEST-other-bot'), 'invalid_init_data'],
    'expired' => [fn (): string => InitDataSigner::valid(now()->getTimestamp() - 7200), 'auth_expired'],
]);

it('refuses an unknown action or reason, a bad source and a missing or oversized value with 422', function (array $override, string $field): void {
    refusedUser();

    postNoAccess(noAccessBody($override))->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(ActionLogEntry::query()->count())->toBe(0);
})->with([
    'an unknown action' => [['action' => 'clicked'], 'action'],
    'no action' => [['action' => null], 'action'],
    'an unknown reason' => [['reason' => 'granted'], 'reason'],
    'a source with capitals' => [['source' => 'Share'], 'source'],
    'a source with a space' => [['source' => 'fb 12'], 'source'],
    'a source of 65 characters' => [['source' => str_repeat('a', 65)], 'source'],
    'a source that is a number' => [['source' => 12], 'source'],
    'no init_data' => [['init_data' => null], 'init_data'],
    'init_data over 4 096 bytes' => [['init_data' => str_repeat('я', 2049)], 'init_data'],
]);

it('reads the report from the JSON body only, never from the query string or a form', function (): void {
    refusedUser();
    $body = noAccessBody();

    test()->postJson('/api/v1/no-access?'.http_build_query($body))->assertUnprocessable();
    test()->post('/api/v1/no-access', $body, ['Accept' => 'application/json'])->assertUnprocessable();

    expect(ActionLogEntry::query()->count())->toBe(0);
});

it('drops the reports of one user over the minute with 204, then takes them again', function (): void {
    config(['rate_limits.no_access.per_user' => 2]);
    refusedUser();
    $this->freezeTime();

    foreach (range(1, 3) as $attempt) {
        postNoAccess(noAccessBody(['init_data' => noAccessLaunch(['query_id' => 'AAHomiNoAccess'.$attempt])]))->assertNoContent();
    }

    expect(ActionLogEntry::query()->count())->toBe(2);

    $this->travel(61)->seconds();
    postNoAccess(noAccessBody(['init_data' => noAccessLaunch(['query_id' => 'AAHomiNoAccessLater'])]))->assertNoContent();

    expect(ActionLogEntry::query()->count())->toBe(3);
});

it('does not move the exchange counter of the sign-in', function (): void {
    refusedUser();
    $value = noAccessLaunch();
    $fingerprint = substr(hash('sha256', (string) InitDataSigner::field($value, 'hash')), 0, 12);

    postNoAccess(noAccessBody(['init_data' => $value]))->assertNoContent();

    expect(RateLimiter::attempts('auth:exchanges:'.$fingerprint))->toBe(0)
        ->and(RateLimiter::attempts('auth:user:'.User::query()->sole()->id))->toBe(0);
});

it('writes the launch value, its hash and the Telegram id to no log line and no action-log row', function (): void {
    refusedUser();
    $values = [
        noAccessLaunch(),
        InitDataSigner::tamper(noAccessLaunch(), 'auth_date', (string) (now()->getTimestamp() - 1)),
        InitDataSigner::valid(now()->getTimestamp() - 7200),
    ];
    $entries = new ArrayObject;
    Log::listen(function (MessageLogged $entry) use ($entries): void {
        $entries->append($entry->level.' '.$entry->message.' '.json_encode(array_map(fn (mixed $value): mixed => $value instanceof Throwable ? (string) $value : $value, $entry->context), JSON_PARTIAL_OUTPUT_ON_ERROR));
    });

    foreach ($values as $value) {
        postNoAccess(noAccessBody(['init_data' => $value, 'source' => null]));
    }
    postNoAccess(noAccessBody(['init_data' => $values[0], 'action' => 'clicked']))->assertUnprocessable();

    $stored = implode("\n", [...$entries->getArrayCopy(), ...ActionLogEntry::query()->get()->map(fn (ActionLogEntry $row): string => json_encode($row->toArray()))->all()]);
    $secrets = [(string) InitDataSigner::TELEGRAM_USER_ID];
    foreach ($values as $value) {
        array_push($secrets, $value, substr($value, 0, 15), (string) InitDataSigner::field($value, 'hash'));
    }

    expect(ActionLogEntry::query()->count())->toBe(1);
    foreach ($secrets as $secret) {
        expect(str_contains($stored, $secret))->toBeFalse('A log line or an action-log row holds the launch value or the Telegram id.');
    }
});

it('keeps the launch value out of a stored Telescope request outside local', function (): void {
    expect(app()->environment('local'))->toBeFalse();
    refusedUser();
    config(['telescope.record_all' => true]);
    (new RequestWatcher(['size_limit' => 64]))->register(app());
    $value = noAccessLaunch();

    Telescope::startRecording(loadMonitoredTags: false);

    try {
        postNoAccess(noAccessBody(['init_data' => $value]))->assertNoContent();

        Telescope::store(app(EntriesRepository::class));
    } finally {
        Telescope::stopRecording();
        Telescope::flushEntries();
    }

    $stored = DB::table('telescope_entries')->where('type', 'request')->pluck('content')->all();

    expect($stored)->toHaveCount(1);
    foreach ([$value, (string) InitDataSigner::field($value, 'hash')] as $secret) {
        expect(str_contains(implode("\n", $stored), $secret))->toBeFalse('A stored Telescope entry holds the launch value.');
    }
});

it('answers no_access posted to POST /events by a signed-in user with 204 and stores nothing', function (): void {
    Sanctum::actingAs(User::factory()->telegram()->create(), ['app:read', 'app:write']);

    $this->postJson('/api/v1/events', ['name' => 'no_access', 'props' => ['action' => 'shown', 'reason' => 'private']])->assertNoContent();

    expect(ActionLogEntry::query()->count())->toBe(0);
});
