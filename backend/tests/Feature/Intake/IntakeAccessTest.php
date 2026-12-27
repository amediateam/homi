<?php

use App\Models\Source;
use App\Models\User;
use Tests\Support\IntakeApi;

it('requires a bearer token on the intake routes', function (string $method, string $uri): void {
    $this->json($method, $uri)->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
})->with([
    'push' => ['POST', '/api/v1/intake/listings'],
    'reconciliation' => ['GET', '/api/v1/intake/listings/missing'],
]);

it('refuses a user token even with the intake ability', function (): void {
    $token = User::factory()->create()->createToken('collector', ['intake:write']);

    $this->withToken($token->plainTextToken)->postJson('/api/v1/intake/listings')
        ->assertForbidden()->assertJsonPath('code', 'forbidden');
});

it('refuses a source token without the intake ability', function (): void {
    $token = Source::factory()->create()->createToken('collector', ['app:write']);

    $this->withToken($token->plainTextToken)->postJson('/api/v1/intake/listings')
        ->assertForbidden()->assertJsonPath('code', 'forbidden');
});

it('refuses a token of an inactive source', function (): void {
    IntakeApi::pushIntake(Source::factory()->inactive()->create(), [IntakeApi::intakeItem()])
        ->assertForbidden()->assertJsonPath('code', 'source_inactive');
});

it('requires a valid Idempotency-Key header', function (?string $key): void {
    IntakeApi::pushIntake(Source::factory()->create(), [IntakeApi::intakeItem()], $key)
        ->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('idempotency_key');
})->with([
    'missing' => [null],
    'invalid character' => ['push/0001'],
    'too short' => ['short'],
    'too long' => [str_repeat('a', 129)],
]);

it('refuses more than 100 items', function (): void {
    IntakeApi::pushIntake(Source::factory()->create(), array_fill(0, 101, IntakeApi::intakeItem()))
        ->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors('items');
});

it('refuses a body above the intake byte limit', function (): void {
    config(['intake.max_body_bytes' => 64]);

    IntakeApi::pushIntake(Source::factory()->create(), [IntakeApi::intakeItem()])
        ->assertStatus(413)->assertJsonPath('code', 'payload_too_large');
});

it('scopes a pushed listing and its idempotency key to the source', function (): void {
    [$first, $second] = Source::factory()->count(2)->create()->all();
    $item = IntakeApi::intakeItem();
    $firstId = IntakeApi::pushIntake($first, [$item])->assertAccepted()->assertJsonPath('data.0.status', 'accepted')->json('data.0.id');
    $secondId = IntakeApi::pushIntake($second, [$item])->assertAccepted()->assertJsonPath('data.0.status', 'accepted')->json('data.0.id');

    expect($firstId)->toBeString()->and($secondId)->toBeString()->not->toBe($firstId);
});

it('answers 404 for a listing held by another source', function (): void {
    [$owner, $other] = Source::factory()->count(2)->create()->all();
    IntakeApi::pushIntake($owner, [IntakeApi::intakeItem(['external_id' => 'foreign-listing'])])->assertAccepted();
    app('auth')->forgetGuards();
    $this->withToken($other->createToken('collector', ['intake:write'])->plainTextToken);

    $foreign = $this->getJson('/api/v1/intake/listings/foreign-listing')->assertNotFound()->assertJsonPath('code', 'not_found');
    app('auth')->forgetGuards();
    $this->getJson('/api/v1/intake/listings/unknown-listing')->assertNotFound()->assertExactJson($foreign->json());
});

it('answers with the stored version, status and timestamps for reconciliation during a user pause', function (): void {
    config(['access.paused' => true]);
    $this->freezeSecond();
    $source = Source::factory()->create();
    $externalId = 'listing:42';
    $firstSeen = now()->toIso8601String();
    $id = IntakeApi::pushIntake($source, [IntakeApi::intakeItem(['external_id' => $externalId])])->assertAccepted()->json('data.0.id');

    $this->travel(1)->minute();
    IntakeApi::pushIntake($source, [
        ['event' => 'withdrawn', 'external_id' => $externalId, 'source_version' => 2],
    ], 'push-0002')->assertAccepted();

    app('auth')->forgetGuards();
    $this->withToken($source->createToken('collector', ['intake:write'])->plainTextToken)
        ->getJson('/api/v1/intake/listings/'.$externalId)->assertOk()->assertExactJson([
            'success' => true,
            'data' => [
                'id' => $id,
                'external_id' => $externalId,
                'source_version' => 2,
                'status' => 'withdrawn',
                'first_seen_at' => $firstSeen,
                'last_event_at' => now()->toIso8601String(),
            ],
        ]);
});

it('reads the batch from the body alone', function (): void {
    $source = Source::factory()->create();

    $this->withToken($source->createToken('collector', ['intake:write'])->plainTextToken)
        ->postJson('/api/v1/intake/listings?schema_version=1&items[0][event]=withdrawn', [], ['Idempotency-Key' => 'push-0001'])
        ->assertUnprocessable()->assertJsonValidationErrors(['schema_version', 'items']);
});
