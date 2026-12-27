<?php

use App\Models\Source;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\IntakeApi;

it('prints a working collector token with only the intake ability and the requested expiry', function (): void {
    $this->freezeSecond();
    $source = Source::factory()->telegramUz()->create();

    expect(Artisan::call('intake:token', ['source' => $source->code, '--days' => '14']))->toBe(Command::SUCCESS);
    $lines = explode("\n", trim(Artisan::output()));
    $token = trim(end($lines));
    $stored = $source->tokens()->sole();

    expect($stored->abilities)->toBe(['intake:write'])
        ->and($stored->expires_at?->toIso8601String())->toBe(now()->addDays(14)->toIso8601String());

    $this->withToken($token)->postJson('/api/v1/intake/listings', [
        'schema_version' => 1,
        'items' => [IntakeApi::intakeItem()],
    ], ['Idempotency-Key' => 'push-0001'])->assertAccepted()->assertJsonPath('data.0.status', 'accepted');
});

it('requires a name for an unknown source and uses the default lifetime', function (): void {
    $this->freezeSecond();
    config(['intake.token_days' => 42]);

    expect(Artisan::call('intake:token', ['source' => 'new_collector']))->toBe(Command::FAILURE)
        ->and(Artisan::output())->toContain('--name');
    expect(Source::query()->where('code', 'new_collector')->exists())->toBeFalse();

    $this->artisan('intake:token', ['source' => 'new_collector', '--name' => 'New collector'])->assertSuccessful();

    $source = Source::query()->where('code', 'new_collector')->sole();
    expect($source->name)->toBe('New collector')
        ->and($source->is_active)->toBeTrue()
        ->and($source->tokens()->sole()->expires_at?->toIso8601String())->toBe(now()->addDays(42)->toIso8601String());
});

it('revokes all tokens of the requested source and issues none', function (): void {
    [$source, $other] = Source::factory()->count(2)->create()->all();
    $first = $source->createToken('collector', ['intake:write']);
    $source->createToken('collector', ['intake:write']);
    $other->createToken('collector', ['intake:write']);

    expect(Artisan::call('intake:token', ['source' => $source->code, '--revoke' => true]))->toBe(Command::SUCCESS);

    expect($source->tokens()->count())->toBe(0)->and($other->tokens()->count())->toBe(1);
    $this->withToken($first->plainTextToken)->getJson('/api/v1/intake/listings/missing')
        ->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
});

it('refuses a token lifetime outside the allowed whole days', function (string $days): void {
    $source = Source::factory()->telegramUz()->create();

    expect(Artisan::call('intake:token', ['source' => $source->code, '--days' => $days]))->toBe(Command::FAILURE)
        ->and(Artisan::output())->toContain('--days')
        ->and($source->tokens()->count())->toBe(0);
})->with(['0', '3651', '1.5']);
