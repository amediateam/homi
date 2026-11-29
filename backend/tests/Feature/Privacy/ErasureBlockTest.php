<?php

use App\Enums\Access\AccessGrantState;
use App\Models\AccessGrant;
use App\Models\ErasureRequest;
use App\Models\User;
use App\Services\Privacy\ErasureService;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\InitDataSigner;

/*
 * DEC-116 (WP-47): a block survives an erasure. Everything else of the old user goes, but the ledger row keeps a mark
 * that the subject was blocked at its erasure, and the same Telegram user signing in later is a new user with a
 * blocked grant, until an operator lifts it. An erasure of an unblocked subject clears the mark.
 */

beforeEach(function (): void {
    Date::setTestNow('2026-11-29 09:00:00');
    Queue::fake();
    Storage::fake('erasure-ledger');
    Storage::fake('tmp');
    config(['erasure.subject_key' => 'block-test-key-0123456789abcdef01234567', 'erasure.ledger_disk' => 'erasure-ledger']);
});

function signInAgain(): TestResponse
{
    return test()->postJson('/api/v1/auth/telegram', ['init_data' => InitDataSigner::valid(now()->getTimestamp())]);
}

function signedInUser(): User
{
    return User::query()->where('telegram_user_id', InitDataSigner::TELEGRAM_USER_ID)->sole();
}

function eraseSignedIn(): void
{
    app(ErasureService::class)->erase(signedInUser(), 'bot');
}

it('refuses a blocked user who erased his data and signs in again, until an operator unblocks him', function (): void {
    signInAgain()->assertOk();
    test()->artisan('access:block', ['user' => (string) signedInUser()->id, '--by' => 'ops', '--reason' => 'spam'])->assertSuccessful();

    eraseSignedIn();

    expect(ErasureRequest::query()->sole()->blocked_at)->not->toBeNull();
    signInAgain()->assertForbidden()->assertJsonPath('code', 'access_denied')->assertJsonPath('reason', 'blocked');
    $returning = signedInUser();
    expect(AccessGrant::query()->find($returning->id)?->state)->toBe(AccessGrantState::Blocked)
        ->and(AccessGrant::query()->find($returning->id)?->admitted_via)->toBeNull()
        ->and($returning->settings()->exists())->toBeTrue();

    test()->artisan('access:unblock', ['user' => (string) $returning->id, '--by' => 'ops', '--reason' => 'appeal'])->assertSuccessful();

    signInAgain()->assertOk();
});

it('lets a user unblocked before his erasure sign in again, and the erasure clears the mark', function (): void {
    signInAgain()->assertOk();
    test()->artisan('access:block', ['user' => (string) signedInUser()->id, '--by' => 'ops', '--reason' => 'spam'])->assertSuccessful();
    eraseSignedIn();
    signInAgain()->assertForbidden();
    test()->artisan('access:unblock', ['user' => (string) signedInUser()->id, '--by' => 'ops', '--reason' => 'appeal'])->assertSuccessful();

    eraseSignedIn();

    expect(ErasureRequest::query()->sole()->blocked_at)->toBeNull();
    signInAgain()->assertOk();
    expect(AccessGrant::query()->find(signedInUser()->id)?->state)->not->toBe(AccessGrantState::Blocked);
});

it('gives a returning user who was never blocked nothing of the old one', function (): void {
    signInAgain()->assertOk();
    $old = signedInUser();
    eraseSignedIn();

    signInAgain()->assertOk();

    $new = signedInUser();
    expect($new->id)->not->toBe($old->id)
        ->and($new->analytics_distinct_id)->not->toBe($old->analytics_distinct_id);
});

it('refuses a first contact while the key is unusable outside local and testing, and lets a known user in', function (): void {
    signInAgain()->assertOk();
    ErasureRequest::factory()->blocked()->create();
    config(['erasure.subject_key' => '']);
    app()->detectEnvironment(fn (): string => 'staging');

    signInAgain()->assertOk();

    User::query()->delete();
    signInAgain()->assertStatus(503)->assertJsonPath('code', 'source_unavailable');
    expect(User::query()->count())->toBe(0);
});
