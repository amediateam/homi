<?php

use App\Enums\SourceListingStatus;
use App\Models\IntakeEvent;
use App\Models\Source;
use App\Models\SourceListing;
use Illuminate\Support\Facades\DB;
use Tests\Support\IntakeApi;

beforeEach(function (): void {
    $this->source = Source::factory()->telegramUz()->create();
});

it('stores a pushed listing encrypted and answers its id', function (): void {
    $response = IntakeApi::pushIntake($this->source, [IntakeApi::intakeItem()])->assertStatus(202)->assertJsonPath('data.0.status', 'accepted');
    $event = IntakeEvent::query()->sole();

    expect($response->json('data.0.id'))->toBe($event->source_listing_id)
        ->and($event->payload['contacts'][0]['phone'])->toBe('+998001234567')
        ->and(DB::table('intake_events')->value('payload'))->not->toContain('998001234567');
});

it('replays the first answer for the same key and body, and refuses another body', function (): void {
    $first = IntakeApi::pushIntake($this->source, [IntakeApi::intakeItem()])->assertStatus(202)->json('data');

    IntakeApi::pushIntake($this->source, [IntakeApi::intakeItem()])->assertOk()->assertJsonPath('data', $first);
    IntakeApi::pushIntake($this->source, [IntakeApi::intakeItem(['rooms' => 3])])->assertStatus(409)->assertJsonPath('code', 'idempotency_conflict');
    expect(IntakeEvent::query()->count())->toBe(1);
});

it('orders the events of a listing by their version', function (): void {
    IntakeApi::pushIntake($this->source, [IntakeApi::intakeItem(['source_version' => 5])], 'push-0005');
    IntakeApi::pushIntake($this->source, [IntakeApi::intakeItem(['source_version' => 5])], 'push-0005b')->assertJsonPath('data.0.status', 'duplicate');
    IntakeApi::pushIntake($this->source, [IntakeApi::intakeItem(['source_version' => 4])], 'push-0004')->assertJsonPath('data.0.status', 'stale');
    IntakeApi::pushIntake($this->source, [['event' => 'withdrawn', 'external_id' => '01JFAKELISTING0000000000001', 'source_version' => 6]], 'push-0006')->assertJsonPath('data.0.status', 'accepted');

    expect(SourceListing::query()->sole())->source_version->toBe(6)->status->toBe(SourceListingStatus::Withdrawn);
});

it('rejects a bad item and takes the others, in the order of the request', function (): void {
    IntakeApi::pushIntake($this->source, [IntakeApi::intakeItem(['external_id' => 'B', 'deal_type' => 'swap']), IntakeApi::intakeItem(['external_id' => 'A']), 'broken' => []])
        ->assertUnprocessable();

    $response = IntakeApi::pushIntake($this->source, [IntakeApi::intakeItem(['external_id' => 'B', 'deal_type' => 'swap']), IntakeApi::intakeItem(['external_id' => 'A'])], 'push-0002')->assertStatus(202);

    expect($response->json('data.*.status'))->toBe(['rejected', 'accepted'])
        ->and($response->json('data.0.errors'))->toHaveKey('deal_type')
        ->and(SourceListing::query()->pluck('external_id')->all())->toBe(['A']);
});
