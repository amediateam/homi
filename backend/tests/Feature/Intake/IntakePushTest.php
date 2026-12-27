<?php

use App\Enums\SourceListingStatus;
use App\Models\IntakeEvent;
use App\Models\Source;
use App\Models\SourceListing;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** One valid pushed listing (WP-102). @return array<string, mixed> */
function intakeItem(array $over = []): array
{
    return array_replace([
        'event' => 'created', 'external_id' => '01JFAKELISTING0000000000001', 'source_version' => 1,
        'post' => ['channel' => ['tg_id' => -1001234567890, 'username' => 'fake_channel', 'title' => 'Fake'], 'message_id' => 42, 'posted_at' => '2026-12-20T10:00:00+05:00'],
        'text' => 'Сдаётся 2-комнатная, +998 00 123-45-67', 'deal_type' => 'rent', 'rent_term' => 'long', 'property_type' => 'apartment',
        'rooms' => 2, 'price' => ['amount_minor' => 50000, 'currency' => 'USD', 'type' => 'fixed'],
        'location' => ['city' => 'tashkent', 'district' => 'chilonzor'],
        'contacts' => [['phone' => '+998001234567', 'role' => 'owner', 'is_primary' => true]],
        'media' => [['type' => 'photo', 'url' => 'https://media.example.test/1.jpg', 'order' => 0]],
    ], $over);
}

function pushIntake(array $items, string $key = 'push-0001', ?Source $source = null): TestResponse
{
    $source ??= test()->source;
    app('auth')->forgetGuards();

    return test()->withToken($source->createToken('collector', ['intake:write'])->plainTextToken)
        ->postJson('/api/v1/intake/listings', ['schema_version' => 1, 'items' => $items], ['Idempotency-Key' => $key]);
}

beforeEach(function (): void {
    $this->source = Source::factory()->telegramUz()->create();
});

it('stores a pushed listing encrypted and answers its id', function (): void {
    $response = pushIntake([intakeItem()])->assertStatus(202)->assertJsonPath('data.0.status', 'accepted');
    $event = IntakeEvent::query()->sole();

    expect($response->json('data.0.id'))->toBe($event->source_listing_id)
        ->and($event->payload['contacts'][0]['phone'])->toBe('+998001234567')
        ->and(DB::table('intake_events')->value('payload'))->not->toContain('998001234567');
});

it('replays the first answer for the same key and body, and refuses another body', function (): void {
    $first = pushIntake([intakeItem()])->assertStatus(202)->json('data');

    pushIntake([intakeItem()])->assertOk()->assertJsonPath('data', $first);
    pushIntake([intakeItem(['rooms' => 3])])->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');
    expect(IntakeEvent::query()->count())->toBe(1);
});

it('orders the events of a listing by their version', function (): void {
    pushIntake([intakeItem(['source_version' => 5])], 'push-0005');
    pushIntake([intakeItem(['source_version' => 5])], 'push-0005b')->assertJsonPath('data.0.status', 'duplicate');
    pushIntake([intakeItem(['source_version' => 4])], 'push-0004')->assertJsonPath('data.0.status', 'stale');
    pushIntake([['event' => 'withdrawn', 'external_id' => '01JFAKELISTING0000000000001', 'source_version' => 6]], 'push-0006')->assertJsonPath('data.0.status', 'accepted');

    expect(SourceListing::query()->sole())->source_version->toBe(6)->status->toBe(SourceListingStatus::Withdrawn);
});

it('rejects a bad item and takes the others, in the order of the request', function (): void {
    pushIntake([intakeItem(['external_id' => 'B', 'deal_type' => 'swap']), intakeItem(['external_id' => 'A']), 'broken' => []])
        ->assertUnprocessable();

    $response = pushIntake([intakeItem(['external_id' => 'B', 'deal_type' => 'swap']), intakeItem(['external_id' => 'A'])], 'push-0002')->assertStatus(202);

    expect($response->json('data.*.status'))->toBe(['rejected', 'accepted'])
        ->and($response->json('data.0.errors'))->toHaveKey('deal_type')
        ->and(SourceListing::query()->pluck('external_id')->all())->toBe(['A']);
});
