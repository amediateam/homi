<?php

use App\Models\ErasureRequest;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/** `privacy:erase` (WP-47): an operator's erasure by internal id, with who and why. */
beforeEach(function (): void {
    Queue::fake();
    Storage::fake('erasure-ledger');
    Storage::fake('tmp');
    config(['erasure.subject_key' => 'command-test-key-0123456789abcdef0123456', 'erasure.ledger_disk' => 'erasure-ledger']);
});

it('erases the user with source operator and prints the subject prefix and the rows', function (): void {
    $user = User::factory()->telegram()->create();

    $this->artisan('privacy:erase', ['user' => (string) $user->id, '--by' => 'ops', '--reason' => 'support ticket'])
        ->expectsOutputToContain('Erased subject')
        ->assertSuccessful();

    expect(User::query()->find($user->id))->toBeNull()
        ->and(ErasureRequest::query()->sole()->source)->toBe('operator');
});

it('refuses without who and why, or with an unknown user, and erases nothing', function (array $arguments): void {
    $user = User::factory()->telegram()->create();

    $this->artisan('privacy:erase', array_map(fn (mixed $value): mixed => $value === 'ID' ? (string) $user->id : $value, $arguments))->assertFailed();

    expect(User::query()->find($user->id))->not->toBeNull();
})->with([
    'no --by' => [['user' => 'ID', '--reason' => 'x']],
    'no --reason' => [['user' => 'ID', '--by' => 'ops']],
    'unknown user' => [['user' => '999999', '--by' => 'ops', '--reason' => 'x']],
]);

it('refuses outside local and testing while ERASURE_SUBJECT_KEY is blank', function (): void {
    config(['erasure.subject_key' => '']);
    app()->detectEnvironment(fn (): string => 'production');
    $user = User::factory()->telegram()->create();

    $this->artisan('privacy:erase', ['user' => (string) $user->id, '--by' => 'ops', '--reason' => 'x'])
        ->expectsOutputToContain('ERASURE_SUBJECT_KEY')
        ->assertFailed();

    expect(User::query()->find($user->id))->not->toBeNull();
});

it('refuses a --by or --reason that holds an identifier, and erases nothing', function (string $option, string $value): void {
    $user = User::factory()->telegram()->create();

    $this->artisan('privacy:erase', ['user' => (string) $user->id, '--by' => 'ops', '--reason' => 'support ticket', $option => $value])
        ->expectsOutputToContain('no phone, e-mail, launch data, Telegram id or @username')
        ->assertFailed();

    expect(User::query()->find($user->id))->not->toBeNull();
})->with([
    'a phone' => ['--reason', 'asked by +998 90 123 45 67'],
    'an e-mail' => ['--reason', 'mail from ivan@example.uz'],
    'launch data' => ['--reason', 'query_id=AAH&user=%7B'],
    'a Telegram id' => ['--reason', 'tg 5512345678 asked'],
    'an @username' => ['--by', '@support_ivan'],
]);

it('says in its help that --by and --reason hold no identifiers', function (): void {
    $this->artisan('help', ['command_name' => 'privacy:erase'])->expectsOutputToContain('no identifiers')->assertSuccessful();
});
