<?php

use App\Enums\Access\AccessGrantState;
use App\Enums\Access\AdmittedVia;
use App\Enums\OwnerHoldReason;
use App\Events\Owner\OwnerListingPublished;
use App\Events\Owner\OwnerListingWithdrawn;
use App\Jobs\Owner\WritePublicPhotos;
use App\Models\AccessGrant;
use App\Models\OwnerListing;
use App\Models\OwnerModerationAction;
use App\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

/** The operator commands of the access gate (WP-40): `access:block` and `access:unblock`, by internal user id. */
const ACCESS_COMMAND_TELEGRAM_ID = 279058397;

it('blocks a user at once on every route, even while a granted decision is cached, and writes one log line without his Telegram id', function (): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => ACCESS_COMMAND_TELEGRAM_ID]);
    Sanctum::actingAs($user, ['app:read', 'app:write']);
    $this->getJson('/api/v1/me')->assertOk();
    $logged = [];
    Log::listen(function (MessageLogged $entry) use (&$logged): void {
        $logged[] = $entry;
    });

    $this->artisan('access:block', ['user' => (string) $user->id, '--by' => 'operator', '--reason' => 'spam from this account'])
        ->expectsOutputToContain("User {$user->id} is blocked.")
        ->assertSuccessful();

    $this->getJson('/api/v1/me')->assertForbidden()->assertJsonPath('code', 'access_denied')->assertJsonPath('reason', 'blocked');
    $this->postJson('/api/v1/events', ['name' => 'app_launch'])->assertForbidden()->assertJsonPath('reason', 'blocked');

    $grant = AccessGrant::query()->sole();
    expect($grant->user_id)->toBe($user->id)
        ->and($grant->state)->toBe(AccessGrantState::Blocked)
        ->and($grant->admitted_via)->toBeNull()
        ->and($logged)->toHaveCount(1)
        ->and($logged[0]->level)->toBe('notice')
        ->and($logged[0]->message)->toBe('Access blocked.')
        // The request id is the context the request before shared with the log (AssignRequestId).
        ->and(Arr::except($logged[0]->context, 'request_id'))->toBe(['user_id' => $user->id, 'by' => 'operator', 'reason' => 'spam from this account'])
        ->and(json_encode($logged[0]->context))->not->toContain((string) ACCESS_COMMAND_TELEGRAM_ID);
});

it('holds the public listings of a blocked user and closes his phone windows, names them, and releases none on unblock', function (): void {
    Queue::fake([WritePublicPhotos::class]);
    Event::fake([OwnerListingWithdrawn::class, OwnerListingPublished::class]);
    $user = User::factory()->telegram()->create();
    $public = OwnerListing::factory()->for($user)->active()->create(['number' => 10000301, 'phone_window_until' => now()->addMinutes(5)]);
    OwnerListing::factory()->for($user)->active()->create(['number' => 10000302, 'held_at' => now()->subDay(), 'hold_reason' => 'votes_fraud']);
    OwnerListing::factory()->for($user)->active()->create(['number' => 10000303, 'withdrawn_at' => now()]);
    $other = OwnerListing::factory()->active()->create(['number' => 10000304]);

    $this->artisan('access:block', ['user' => (string) $user->id, '--by' => 'operator', '--reason' => 'fraud'])
        ->expectsOutputToContain('His listings are on hold now: 10000301.')
        ->assertSuccessful();

    expect($public->refresh()->held_at)->not->toBeNull()
        ->and($public->hold_reason)->toBe(OwnerHoldReason::Moderator)
        ->and($public->phone_window_until)->toBeNull()
        ->and($other->refresh()->held_at)->toBeNull()
        ->and(OwnerModerationAction::query()->sole()->only(['owner_listing_id', 'action', 'by']))
        ->toBe(['owner_listing_id' => $public->id, 'action' => 'hold', 'by' => 'operator']);
    Event::assertDispatchedTimes(OwnerListingWithdrawn::class, 1);

    $this->artisan('access:unblock', ['user' => (string) $user->id, '--by' => 'operator', '--reason' => 'a mistake'])
        ->expectsOutputToContain('His listings stay on hold: 10000301, 10000302.')
        ->assertSuccessful();
    expect($public->refresh()->held_at)->not->toBeNull();
    Event::assertNotDispatched(OwnerListingPublished::class);
});

it('holds on a second run what a blocked user still has public, a paused listing too, and then finds nothing more', function (): void {
    Queue::fake([WritePublicPhotos::class]);
    Event::fake([OwnerListingWithdrawn::class, OwnerListingPublished::class]);
    $user = User::factory()->telegram()->create();
    AccessGrant::factory()->for($user)->blocked()->create();
    $active = OwnerListing::factory()->for($user)->active()->create(['number' => 10000301]);
    $paused = OwnerListing::factory()->for($user)->paused()->create(['number' => 10000302]);
    $rented = OwnerListing::factory()->for($user)->active()->create(['number' => 10000303, 'status' => 'rented']);
    $again = fn () => $this->artisan('access:block', ['user' => (string) $user->id, '--by' => 'operator', '--reason' => 'fraud']);

    $again()->expectsOutputToContain("User {$user->id} is blocked already.")->expectsOutputToContain('His listings are on hold now:')->assertSuccessful();
    $again()->doesntExpectOutputToContain('His listings are on hold now:')->assertSuccessful();

    expect($active->refresh()->held_at)->not->toBeNull()
        ->and($paused->refresh()->held_at)->not->toBeNull()
        ->and($paused->status->value)->toBe('paused')
        ->and($rented->refresh()->held_at)->toBeNull()
        ->and(OwnerModerationAction::query()->where('action', 'hold')->pluck('owner_listing_id')->sort()->values()->all())
        ->toBe(collect([$active->id, $paused->id])->sort()->values()->all());
    Event::assertDispatchedTimes(OwnerListingWithdrawn::class, 2);
});

it('keeps how a blocked user had been admitted, and gives the admission back on unblock', function (): void {
    $grant = AccessGrant::factory()->create(['admitted_via' => AdmittedVia::Invite]);
    config(['access.mode' => 'invite']);
    Sanctum::actingAs($grant->user, ['app:read']);

    $this->artisan('access:block', ['user' => (string) $grant->user_id, '--by' => 'operator', '--reason' => 'checking a report'])->assertSuccessful();
    expect($grant->refresh()->state)->toBe(AccessGrantState::Blocked)
        ->and($grant->admitted_via)->toBe(AdmittedVia::Invite);
    $this->getJson('/api/v1/me')->assertForbidden()->assertJsonPath('reason', 'blocked');

    $this->artisan('access:unblock', ['user' => (string) $grant->user_id, '--by' => 'operator', '--reason' => 'the report was wrong'])
        ->expectsOutputToContain("User {$grant->user_id} is unblocked.")
        ->assertSuccessful();

    expect($grant->refresh()->state)->toBe(AccessGrantState::Admitted)
        ->and($grant->admitted_via)->toBe(AdmittedVia::Invite);
    $this->getJson('/api/v1/me')->assertOk();
});

it('deletes on unblock the grant of a user blocked before any admission, so the gate decides for him as for anyone', function (): void {
    $grant = AccessGrant::factory()->blockedBeforeAdmission()->create();
    config(['access.mode' => 'private']);
    Sanctum::actingAs($grant->user, ['app:read']);
    $this->getJson('/api/v1/me')->assertForbidden()->assertJsonPath('reason', 'blocked');

    $this->artisan('access:unblock', ['user' => (string) $grant->user_id, '--by' => 'operator', '--reason' => 'blocked by mistake'])->assertSuccessful();

    expect(AccessGrant::query()->count())->toBe(0);
    $this->getJson('/api/v1/me')->assertForbidden()->assertJsonPath('reason', 'private');
});

it('changes nothing and writes no log line for a user blocked already, or one not blocked', function (string $command, ?AccessGrantState $state, string $output): void {
    $user = User::factory()->telegram()->create();

    if ($state !== null) {
        AccessGrant::factory()->for($user)->create(['state' => $state]);
    }

    $before = AccessGrant::query()->get()->toArray();
    $logged = [];
    Log::listen(function (MessageLogged $entry) use (&$logged): void {
        $logged[] = $entry;
    });

    $this->artisan($command, ['user' => (string) $user->id, '--by' => 'operator', '--reason' => 'again'])
        ->expectsOutputToContain(sprintf($output, $user->id))
        ->assertSuccessful();

    expect(AccessGrant::query()->get()->toArray())->toBe($before)
        ->and($logged)->toBe([]);
})->with([
    'block a blocked user' => ['access:block', AccessGrantState::Blocked, 'User %d is blocked already.'],
    'unblock a user without a grant' => ['access:unblock', null, 'User %d is not blocked.'],
    'unblock an admitted user' => ['access:unblock', AccessGrantState::Admitted, 'User %d is not blocked.'],
]);

it('refuses to run without who and why, or without a known internal user id', function (string $command, array $arguments, string $error): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => ACCESS_COMMAND_TELEGRAM_ID]);
    $arguments = ['user' => (string) $user->id, '--by' => 'operator', '--reason' => 'spam', ...$arguments];

    $this->artisan($command, $arguments)->expectsOutputToContain($error)->assertFailed();

    expect(AccessGrant::query()->count())->toBe(0);
})->with([
    'block without --by' => ['access:block', ['--by' => null], '--by is required'],
    'block with a blank --reason' => ['access:block', ['--reason' => '  '], '--reason is required'],
    'unblock without --reason' => ['access:unblock', ['--reason' => null], '--reason is required'],
    'block by a Telegram id' => ['access:block', ['user' => (string) ACCESS_COMMAND_TELEGRAM_ID], 'There is no user '.ACCESS_COMMAND_TELEGRAM_ID],
    'block an id that is no number' => ['access:block', ['user' => 'abc'], 'internal user id'],
    'unblock an unknown id' => ['access:unblock', ['user' => '999999'], 'There is no user 999999'],
]);

it('lets a team account through the pause and shuts it out again, with one log line each time and no Telegram id', function (): void {
    config(['access.paused' => true]);
    $user = User::factory()->telegram()->create(['telegram_user_id' => ACCESS_COMMAND_TELEGRAM_ID]);
    Sanctum::actingAs($user, ['app:read']);
    $me = function () use ($user) {
        Sanctum::actingAs($user->refresh(), ['app:read']);

        return $this->getJson('/api/v1/me');
    };
    $me()->assertForbidden()->assertJsonPath('reason', 'paused');
    $logged = [];
    Log::listen(function (MessageLogged $entry) use (&$logged): void {
        $logged[] = [$entry->level, $entry->message, Arr::except($entry->context, 'request_id')];
    });

    $this->artisan('access:team', ['user' => (string) $user->id, '--by' => 'operator', '--reason' => 'checks the repair'])
        ->expectsOutputToContain("User {$user->id} is a team account now.")->assertSuccessful();
    $me()->assertOk();
    $this->artisan('access:team', ['user' => (string) $user->id, '--by' => 'operator', '--reason' => 'again'])
        ->expectsOutputToContain('is a team account already')->assertSuccessful();

    $this->artisan('access:team', ['user' => (string) $user->id, '--by' => 'operator', '--reason' => 'done', '--remove' => true])
        ->expectsOutputToContain("User {$user->id} is not a team account any more.")->assertSuccessful();
    $me()->assertForbidden()->assertJsonPath('reason', 'paused');
    $this->artisan('access:team', ['user' => (string) $user->id, '--by' => 'operator', '--reason' => 'again', '--remove' => true])
        ->expectsOutputToContain('is not a team account.')->assertSuccessful();

    expect($logged)->toBe([
        ['notice', 'Team access given.', ['user_id' => $user->id, 'by' => 'operator', 'reason' => 'checks the repair']],
        ['notice', 'Team access removed.', ['user_id' => $user->id, 'by' => 'operator', 'reason' => 'done']],
    ]);
});

it('keeps a blocked team account out during the pause', function (): void {
    config(['access.paused' => true]);
    $grant = AccessGrant::factory()->blocked()->create();

    $this->artisan('access:team', ['user' => (string) $grant->user_id, '--by' => 'operator', '--reason' => 'a mistake'])->assertSuccessful();

    Sanctum::actingAs($grant->user->refresh(), ['app:read']);
    $this->getJson('/api/v1/me')->assertForbidden()->assertJsonPath('reason', 'blocked');
});

it('makes nobody a team account without who and why, or without a known internal user id', function (array $arguments, string $error): void {
    $user = User::factory()->telegram()->create(['telegram_user_id' => ACCESS_COMMAND_TELEGRAM_ID]);

    $this->artisan('access:team', ['user' => (string) $user->id, '--by' => 'operator', '--reason' => 'checks', ...$arguments])
        ->expectsOutputToContain($error)->assertFailed();

    expect(User::query()->where('is_team', true)->count())->toBe(0);
})->with([
    'no --by' => [['--by' => null], '--by is required'],
    'a blank --reason' => [['--reason' => ' '], '--reason is required'],
    'a Telegram id' => [['user' => (string) ACCESS_COMMAND_TELEGRAM_ID], 'There is no user '],
]);
