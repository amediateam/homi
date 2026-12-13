<?php

use App\Enums\Delivery\CardMessageState;
use App\Enums\OwnerHoldReason;
use App\Enums\OwnerListingStatus;
use App\Jobs\Delivery\RepeatTakedownFanOut;
use App\Jobs\Owner\WritePublicPhotos;
use App\Models\BotListingMessage;
use App\Models\ListingMark;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Owner\OwnerModeration;
use App\Services\Owner\OwnerRetention;
use App\Services\Owner\OwnerStatuses;
use App\Services\Privacy\ErasureService;
use App\Telegram\Assets\PhotoRegistry;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Telegram\FakeBotApi;

beforeEach(function (): void {
    $this->freezeTime();
    config(['analytics.posthog.host' => '', 'erasure.subject_key' => 'test-erasure-key-for-native-cards-0001']);
    Storage::fake(config('media.disks.tmp'));
    Queue::fake([RepeatTakedownFanOut::class, WritePublicPhotos::class]);
    $this->api = FakeBotApi::install();
    app(PhotoRegistry::class)->remember('withdrawn', ['photo' => [['file_id' => 'native-test-placeholder']]]);
});

it('dispatches source edits for held, removed and rented listings and leaves paused copies alone', function (string $reason): void {
    $listing = OwnerListing::factory()->active()->create();
    $copy = BotListingMessage::factory()->for(User::factory()->telegram())->create(['listing_number' => $listing->number, 'is_photo' => true]);

    match ($reason) {
        'held' => app(OwnerModeration::class)->hold($listing, OwnerHoldReason::Moderator, 'test'),
        'removed' => app(OwnerStatuses::class)->change($listing, OwnerListingStatus::Removed),
        'rented' => app(OwnerStatuses::class)->change($listing, OwnerListingStatus::Rented),
        'paused' => app(OwnerStatuses::class)->change($listing, OwnerListingStatus::Paused),
    };

    Queue::assertNotPushed(RepeatTakedownFanOut::class);
    expect(ListingMark::query()->find($listing->number)?->taken_down_at)->toBeNull();
    if ($reason === 'paused') {
        $this->api->assertNothingSent();
        expect($copy->refresh()->state)->toBe(CardMessageState::Sent);

        return;
    }

    expect($copy->refresh()->state)->toBe(CardMessageState::EditedWithdrawn);
    $this->api->assertSent('editMessageCaption', fn (array $params): bool => $params['message_id'] === $copy->message_id
        && str_ends_with($params['caption'], '🚫 Объявление снято'));
})->with(['held', 'removed', 'rented', 'paused']);

it('marks the number and replaces sent and late photo cards after withdrawal, erasure or purge', function (string $reason): void {
    $owner = User::factory()->create();
    $listings = collect([OwnerListing::factory()->for($owner)->active()->create()]);
    if ($reason === 'erased') {
        $listings->push(OwnerListing::factory()->for($owner)->paused()->create());
    }
    $sent = $listings->map(fn (OwnerListing $listing): BotListingMessage => BotListingMessage::factory()->for(User::factory()->telegram())
        ->create(['listing_number' => $listing->number, 'is_photo' => true]));

    $listing = $listings->first();
    match ($reason) {
        'withdrawn' => app(OwnerModeration::class)->withdraw($listing, 'test', 'test'),
        'erased' => app(ErasureService::class)->erase($owner, 'bot'),
        'purged' => (function () use ($listing): void {
            $listing->forceFill(['left_feed_at' => now()->subDays(100), 'status' => OwnerListingStatus::Removed])->save();
            expect(app(OwnerRetention::class)->purge($listing->id))->toBeTrue();
        })(),
    };

    Queue::assertPushedTimes(RepeatTakedownFanOut::class, $listings->count());
    foreach ($listings as $index => $entry) {
        expect(ListingMark::query()->find($entry->number)?->taken_down_at)->not->toBeNull()
            ->and($sent[$index]->refresh()->state)->toBe(CardMessageState::EditedTakedown);
        Queue::assertPushed(RepeatTakedownFanOut::class, fn (RepeatTakedownFanOut $job): bool => $job->number === $entry->number
            && $job->delay->equalTo(now()->addMinutes(5)));
    }

    $late = $listings->map(fn (OwnerListing $entry, int $index): BotListingMessage => BotListingMessage::factory()
        ->for($sent[$index]->user)->create(['listing_number' => $entry->number, 'is_photo' => true]));
    $this->travel(5)->minutes();

    foreach ($listings as $index => $entry) {
        app()->call([new RepeatTakedownFanOut($entry->number), 'handle']);
        expect($late[$index]->refresh()->state)->toBe(CardMessageState::EditedTakedown);
        foreach ([$sent[$index], $late[$index]] as $copy) {
            $this->api->assertSent('editMessageMedia', fn (array $params): bool => $params['message_id'] === $copy->message_id
                && $params['media'] === ['type' => 'photo', 'caption' => '🚫 Объявление снято', 'parse_mode' => 'HTML', 'media' => 'native-test-placeholder']
                && $params['reply_markup'] === ['inline_keyboard' => []]);
        }
    }
})->with(['withdrawn', 'erased', 'purged']);
