<?php

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Events\Listings\ListingWithdrawn;
use App\Events\Telegram\ChatUnreachable;
use App\Jobs\Delivery\EditCardWithdrawn;
use App\Models\BotListingMessage;
use App\Models\ListingMark;
use App\Models\RadarOutboxItem;
use App\Models\User;
use App\Services\Delivery\CardEditor;
use App\Services\Sources\Data\ListingSummary;
use App\Telegram\Assets\PhotoRegistry;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeListingSource;
use Tests\Support\ListingArrays;
use Tests\Support\Telegram\FakeBotApi;

beforeEach(function (): void {
    $this->api = FakeBotApi::install();
    $this->user = User::factory()->telegram()->create();
});

function runWithdrawnCardJob(EditCardWithdrawn $job): void
{
    $job->withFakeQueueInteractions();
    $job->middleware()[1]->handle($job, fn (EditCardWithdrawn $job) => $job->handle(app(CardEditor::class)));
}

it('edits the correct field with the withdrawal notice and clears the keyboard', function (bool $photo, string $method, string $field): void {
    $copy = BotListingMessage::factory()->for($this->user)->create(['listing_number' => 100001, 'is_photo' => $photo]);

    ListingWithdrawn::dispatch($copy->listing_number, 'source');

    $this->api->assertSent($method, fn (array $params): bool => str_contains($params[$field], '🚫 Объявление снято')
        && $params['reply_markup'] === ['inline_keyboard' => []]);
    expect($copy->refresh()->state)->toBe(CardMessageState::EditedWithdrawn)->and($copy->edited_at)->not->toBeNull();
})->with([[true, 'editMessageCaption', 'caption'], [false, 'editMessageText', 'text']]);

it('upgrades an already edited photo to the placeholder, caches it and retries a refused file id once', function (): void {
    $copy = BotListingMessage::factory()->for($this->user)->create(['state' => CardMessageState::EditedWithdrawn, 'is_photo' => true]);
    ListingMark::factory()->create(['listing_number' => $copy->listing_number, 'taken_down_at' => now()]);
    $registry = app(PhotoRegistry::class);
    $registry->remember('withdrawn', ['photo' => [['file_id' => 'old-placeholder']]]);
    $this->api->answer('editMessageMedia',
        FakeBotApi::error(400, 'Bad Request: wrong file identifier'),
        FakeBotApi::ok(['photo' => [['file_id' => 'new-placeholder']]]),
    );

    ListingWithdrawn::dispatch($copy->listing_number, 'takedown');

    expect($this->api->methods())->toBe(['editMessageMedia', 'editMessageMedia'])
        ->and($this->api->calls()[0][1]['media']['media'])->toBe('old-placeholder')
        ->and($this->api->calls()[1][1]['media'])->toBe(['type' => 'photo', 'caption' => '🚫 Объявление снято', 'parse_mode' => 'HTML', 'media' => 'attach://placeholder'])
        ->and($this->api->calls()[1][1]['reply_markup'])->toBe(['inline_keyboard' => []])
        ->and($registry->fileId('withdrawn'))->toBe('new-placeholder')
        ->and($copy->refresh()->state)->toBe(CardMessageState::EditedTakedown);
});

it('handles definite edit outcomes and signals a chat refusal', function (array $answer, CardMessageState $state, bool $blocked): void {
    Event::fake([ChatUnreachable::class]);
    $copy = BotListingMessage::factory()->for($this->user)->create(['is_photo' => false]);
    $this->api->answer('editMessageText', $answer);
    $job = new EditCardWithdrawn($copy->id, $copy->user_id, 'source');

    runWithdrawnCardJob($job);

    $job->assertNotReleased()->assertNotFailed();
    expect($copy->refresh()->state)->toBe($state);
    Event::assertDispatchedTimes(ChatUnreachable::class, (int) $blocked);
})->with([
    'already changed' => [FakeBotApi::notModified(), CardMessageState::EditedWithdrawn, false],
    'too old' => [FakeBotApi::error(400, "Bad Request: message can't be edited"), CardMessageState::EditFailed, false],
    'deleted' => [FakeBotApi::error(400, 'Bad Request: message to edit not found'), CardMessageState::EditFailed, false],
    'chat unreachable' => [FakeBotApi::blocked(), CardMessageState::EditFailed, true],
]);

it('releases an ambiguous edit to retry through the middleware', function (array|string $answer): void {
    $copy = BotListingMessage::factory()->for($this->user)->create(['is_photo' => false]);
    $this->api->answer('editMessageText', $answer);

    $job = new EditCardWithdrawn($copy->id, $copy->user_id, 'source');
    runWithdrawnCardJob($job);

    $job->assertReleased(5);
    expect($copy->refresh()->state)->toBe(CardMessageState::Sent);

    $this->travel(5)->seconds();
    runWithdrawnCardJob(new EditCardWithdrawn($copy->id, $copy->user_id, 'source'));
    expect($copy->refresh()->state)->toBe(CardMessageState::EditedWithdrawn)
        ->and($this->api->methods())->toBe(['editMessageText', 'editMessageText']);
})->with([[FakeBotApi::serverError()], [FakeBotApi::connectionFailure()]]);

it('deletes the unsent outbox rows and a second event has no work', function (): void {
    $copy = BotListingMessage::factory()->for($this->user)->create(['is_photo' => false]);
    $unsent = RadarOutboxItem::factory()->create(['listing_number' => $copy->listing_number]);
    $sent = RadarOutboxItem::factory()->create(['listing_number' => $copy->listing_number, 'sent_at' => now()]);
    $other = RadarOutboxItem::factory()->create(['listing_number' => $copy->listing_number + 1]);

    ListingWithdrawn::dispatch($copy->listing_number, 'source');

    expect(RadarOutboxItem::query()->whereKey($unsent->id)->exists())->toBeFalse()
        ->and(RadarOutboxItem::query()->whereKey([$sent->id, $other->id])->count())->toBe(2)
        ->and($copy->refresh()->state)->toBe(CardMessageState::EditedWithdrawn);

    Queue::fake([EditCardWithdrawn::class]);
    ListingWithdrawn::dispatch($copy->listing_number, 'source');
    Queue::assertNotPushed(EditCardWithdrawn::class);
});

it('dispatches one edit per eligible copy across chunk boundaries', function (): void {
    Queue::fake([EditCardWithdrawn::class]);
    $copies = BotListingMessage::factory()->count(1000)->for($this->user)->create(['listing_number' => 100001]);
    BotListingMessage::factory()->for($this->user)->create(['listing_number' => 100001, 'state' => CardMessageState::EditFailed]);

    ListingWithdrawn::dispatch(100001, 'source');

    $jobs = Queue::pushed(EditCardWithdrawn::class);
    expect($jobs->pluck('copyId')->all())->toBe($copies->modelKeys())
        ->and($jobs->pluck('queue')->unique()->all())->toBe(['notifications']);
    $this->api->assertNothingSent();
});

it('keeps the withdrawal line when a source title is longer than a Telegram caption', function (): void {
    $source = FakeListingSource::bind();
    $source->preview = fn (int $number): ListingSummary => ListingSummary::fromArray(
        ListingArrays::preview(['number' => $number, 'title' => str_repeat('🏠', 600)]),
    );
    $copy = BotListingMessage::factory()->for($this->user)->create(['is_photo' => true]);

    ListingWithdrawn::dispatch($copy->listing_number, 'source');

    $this->api->assertSent('editMessageCaption', fn (array $params): bool => str_ends_with($params['caption'], '🚫 Объявление снято'));
    $this->api->assertNoViolations();
});

it('never edits a phone reply or an album photo for a source withdrawal', function (): void {
    $card = BotListingMessage::factory()->for($this->user)->create(['listing_number' => 100001, 'origin' => CardOrigin::Number, 'is_photo' => false]);
    $companions = [CardOrigin::Phone, CardOrigin::Album];
    $rows = array_map(fn (CardOrigin $origin): BotListingMessage => BotListingMessage::factory()->for($this->user)->create([
        'listing_number' => 100001, 'origin' => $origin, 'is_photo' => false,
    ]), $companions);

    ListingWithdrawn::dispatch(100001, 'source');

    $edited = array_map(fn (array $call): int => $call[1]['message_id'], $this->api->calls());
    expect($edited)->toBe([$card->message_id]);
    foreach ($rows as $row) {
        expect($row->refresh()->state)->toBe(CardMessageState::Sent);
    }

    Queue::fake([EditCardWithdrawn::class]);
    ListingWithdrawn::dispatch(100001, 'source');
    Queue::assertNotPushed(EditCardWithdrawn::class, fn (EditCardWithdrawn $job): bool => in_array($job->copyId, array_map(fn (BotListingMessage $row): int => $row->id, $rows), true));
});

it('fans a takedown out over an edit_failed card but a source withdrawal skips it', function (): void {
    Queue::fake([EditCardWithdrawn::class]);
    $failed = BotListingMessage::factory()->for($this->user)->create(['listing_number' => 100001, 'state' => CardMessageState::EditFailed]);

    ListingWithdrawn::dispatch(100001, 'source');
    Queue::assertNotPushed(EditCardWithdrawn::class);

    ListingWithdrawn::dispatch(100001, 'takedown');
    expect(Queue::pushed(EditCardWithdrawn::class)->pluck('copyId')->all())->toBe([$failed->id]);
});
