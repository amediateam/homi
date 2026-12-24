<?php

use App\Models\Source;
use App\Models\User;
use App\Services\Identity\TokenIssuer;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;

/*
 * WP-70 (`docs/security/incident.md`): `security:end-sessions` ends every session of the Mini App after the bot token
 * leaked, and nothing else — a token of another name stays — asks first unless `--force`, and leaves one log line.
 */

beforeEach(function (): void {
    $this->lines = new ArrayObject;
    Log::listen(function (MessageLogged $entry): void {
        if ($entry->message === 'Mini App sessions ended by an operator.') {
            $this->lines[] = [$entry->level, $entry->context['sessions'] ?? null, $entry->context['reason'] ?? null];
        }
    });
});

/** Signs a user in and gives the plain token of his session. */
function openSession(?User $user = null): string
{
    return app(TokenIssuer::class)->issue($user ?? User::factory()->telegram()->create())->plainTextToken;
}

it('ends the sessions of every user, keeps the tokens of other names and logs the count with the reason', function (): void {
    $user = User::factory()->telegram()->create();
    $token = openSession($user);
    openSession($user);
    openSession();
    $user->createToken('arm', ['arm:read']);
    Source::factory()->create()->createToken('collector', ['intake:write']);

    $this->artisan('security:end-sessions', ['--reason' => ' the bot token leaked ', '--force' => true])
        ->expectsOutputToContain('3 sessions ended.')
        ->assertSuccessful();

    expect(PersonalAccessToken::query()->orderBy('name')->pluck('name')->all())->toBe(['arm', 'collector'])
        ->and($this->lines->getArrayCopy())->toBe([['notice', 3, 'the bot token leaked']]);
    $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
});

it('ends more sessions than one batch holds', function (): void {
    $user = User::factory()->telegram()->create();
    $rows = array_map(fn (int $number): array => [
        'tokenable_type' => $user->getMorphClass(),
        'tokenable_id' => $user->id,
        'name' => TokenIssuer::NAME,
        'token' => hash('sha256', "session {$number}"),
    ], range(1, 1001));

    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('personal_access_tokens')->insert($chunk);
    }

    $this->artisan('security:end-sessions', ['--reason' => 'drill', '--force' => true])
        ->expectsOutputToContain('1001 sessions ended.')
        ->assertSuccessful();

    expect(PersonalAccessToken::query()->count())->toBe(0)
        ->and($this->lines->getArrayCopy())->toBe([['notice', 1001, 'drill']]);
});

it('asks first without --force, and changes nothing when the operator declines', function (string $answer, bool $ends): void {
    openSession();
    openSession();

    $this->artisan('security:end-sessions', ['--reason' => 'drill'])
        ->expectsConfirmation('End all 2 sessions of the Mini App?', $answer)
        ->assertExitCode($ends ? 0 : 1);

    expect(PersonalAccessToken::query()->count())->toBe($ends ? 0 : 2)
        ->and($this->lines)->toHaveCount($ends ? 1 : 0);
})->with([
    'declined' => ['no', false],
    'confirmed' => ['yes', true],
]);

it('refuses to run without a usable reason, --force or not', function (?string $reason): void {
    openSession();

    $this->artisan('security:end-sessions', ['--reason' => $reason, '--force' => true])
        ->expectsOutputToContain('--reason is required')
        ->assertFailed();

    expect(PersonalAccessToken::query()->count())->toBe(1)
        ->and($this->lines)->toHaveCount(0);
})->with([
    'missing' => [null],
    'blank' => ['  '],
    'longer than 255 characters' => [str_repeat('я', 256)],
]);

it('succeeds without a question when there is no session', function (): void {
    User::factory()->telegram()->create()->createToken('arm', ['arm:read']);

    $this->artisan('security:end-sessions', ['--reason' => 'drill'])
        ->expectsOutputToContain('There is no session to end.')
        ->assertSuccessful();

    expect(PersonalAccessToken::query()->count())->toBe(1);
});
