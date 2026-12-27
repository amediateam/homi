<?php

use App\Enums\ChannelListingStatus;
use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Events\Listings\ListingWithdrawn;
use App\Jobs\Delivery\EditCardWithdrawn;
use App\Jobs\Delivery\RepeatTakedownFanOut;
use App\Jobs\Intake\ProcessIntakeEvent;
use App\Listeners\Delivery\FanOutWithdrawnEdits;
use App\Models\BotListingMessage;
use App\Models\ChannelListing;
use App\Models\IntakeEvent;
use App\Models\Source;
use App\Models\User;
use App\Services\Delivery\CardEditor;
use App\Services\Listings\TakedownListingSource;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Pennant\Feature;
use Tests\Support\IntakeApi;
use Tests\Support\Telegram\FakeBotApi;

beforeEach(function (): void {
    Queue::fake();
    Event::fake([ListingWithdrawn::class]);
    config(['contacts.author_key_secret' => str_repeat('k', 32)]);
    Artisan::call('reference:load');
    config(['sources.native_stubs' => false]);
    foreach (['source.reference', 'source.cities', 'source.listings.card'] as $feature) {
        Feature::globally()->activate($feature, ['everyone' => 'native']);
    }
});

/** @param array<string, mixed> $changes */
function channelCardPush(Source $source, int $version, array $changes = []): void
{
    IntakeApi::pushIntake($source, [IntakeApi::intakeItem(['source_version' => $version] + $changes)], "channel-cards-{$version}")->assertJsonPath('data.0.status', 'accepted');
    app()->call([new ProcessIntakeEvent(IntakeEvent::query()->where('source_version', $version)->sole()->id), 'handle']);
}

it('tells the chats once when a listing closes, and nobody when it was never sent', function (): void {
    $source = Source::factory()->create();
    channelCardPush($source, 1);
    channelCardPush($source, 2, ['event' => 'withdrawn', 'lifecycle_status' => 'rented']);
    Event::assertNotDispatched(ListingWithdrawn::class);

    channelCardPush($source, 3);
    $number = ChannelListing::query()->sole()->number;
    BotListingMessage::factory()->create(['listing_number' => $number]);
    channelCardPush($source, 4, ['event' => 'withdrawn', 'lifecycle_status' => 'rented']);
    channelCardPush($source, 5, ['event' => 'withdrawn']);

    Event::assertDispatchedTimes(ListingWithdrawn::class, 1);
    Event::assertDispatched(ListingWithdrawn::class, fn (ListingWithdrawn $event): bool => $event->number === $number && $event->cause === 'source');
});

it('takes the whole message down when the phone or the channel is removed', function (string $command, array $arguments): void {
    channelCardPush(Source::factory()->create(), 1);
    $listing = ChannelListing::query()->sole();
    BotListingMessage::factory()->create(['listing_number' => $listing->number]);

    expect(Artisan::call($command, array_map(fn (mixed $value): mixed => $value === ':number' ? (string) $listing->number : $value, $arguments)))->toBe(0);

    Event::assertDispatched(ListingWithdrawn::class, fn (ListingWithdrawn $event): bool => $event->number === $listing->number && $event->cause === 'takedown');
})->with([
    'phone' => ['intake:remove-phone', ['listing' => ':number', '--force' => true, '--by' => 'op', '--reason' => 'requested']],
    'channel' => ['intake:channel', ['channel' => '@fake_channel', '--opt-out' => true]],
]);

it('edits the card and the phone reply of a removed listing in the chat itself (WP-112)', function (string $command, array $arguments): void {
    $api = FakeBotApi::install();
    $user = User::factory()->telegram()->create();
    $source = Source::factory()->create();
    channelCardPush($source, 1);
    $listing = ChannelListing::query()->sole();
    $copies = array_map(fn (CardOrigin $origin): BotListingMessage => BotListingMessage::factory()->for($user)
        ->create(['listing_number' => $listing->number, 'origin' => $origin, 'is_photo' => false]), [CardOrigin::Number, CardOrigin::Phone]);
    Artisan::call($command, array_map(fn (mixed $value): mixed => $value === ':number' ? (string) $listing->number : $value, $arguments));

    app(FanOutWithdrawnEdits::class)->fanOut(new ListingWithdrawn($listing->number, 'takedown'));
    foreach (Queue::pushed(EditCardWithdrawn::class) as $job) {
        $this->travel(1)->seconds(); // one edit a second for each chat
        $job->withFakeQueueInteractions();
        $job->middleware()[1]->handle($job, fn (EditCardWithdrawn $job) => $job->handle(app(CardEditor::class)));
    }

    expect($api->methods())->toBe(['editMessageText', 'editMessageText'])
        ->and(array_map(fn (BotListingMessage $copy): CardMessageState => $copy->refresh()->state, $copies))
        ->toBe([CardMessageState::EditedTakedown, CardMessageState::EditedTakedown]);
    Queue::assertPushed(RepeatTakedownFanOut::class, 1);
})->with([
    'phone' => ['intake:remove-phone', ['listing' => ':number', '--force' => true, '--by' => 'op', '--reason' => 'requested']],
    'channel' => ['intake:channel', ['channel' => '@fake_channel', '--opt-out' => true]],
]);

it('lets a removed listing come back once its channel is taken again (WP-112)', function (): void {
    $source = Source::factory()->create();
    channelCardPush($source, 1);
    $number = ChannelListing::query()->sole()->number;
    Artisan::call('intake:channel', ['channel' => '@fake_channel', '--opt-out' => true]);
    expect(TakedownListingSource::isTakenDown($number))->toBeTrue();

    Artisan::call('intake:channel', ['channel' => '@fake_channel', '--opt-in' => true]);
    channelCardPush($source, 2);

    expect(ChannelListing::query()->sole())->number->toBe($number)->status->toBe(ChannelListingStatus::Active)
        ->and(TakedownListingSource::isTakenDown($number))->toBeFalse();
});

it('tells the chats when a listing expires', function (): void {
    $listing = ChannelListing::factory()->create();
    $listing->sourceListing->update(['last_event_at' => now()->subDays(61)]);
    BotListingMessage::factory()->create(['listing_number' => $listing->number]);
    Artisan::call('intake:expire');

    Event::assertDispatched(ListingWithdrawn::class, fn (ListingWithdrawn $event): bool => $event->number === $listing->number && $event->cause === 'source');
    expect($listing->refresh()->status)->toBe(ChannelListingStatus::Withdrawn)
        ->and(TakedownListingSource::isTakenDown($listing->number))->toBeFalse();
});

it('finds cards sent while their listings were leaving, a whole channel too', function (): void {
    $gone = ChannelListing::factory()->count(12)->create(['status' => ChannelListingStatus::Withdrawn, 'left_feed_at' => now()]);
    $open = ChannelListing::factory()->create();
    foreach ([...$gone, $open] as $listing) {
        BotListingMessage::factory()->create(['listing_number' => $listing->number, 'state' => CardMessageState::Sent]);
    }

    $this->artisan('delivery:recheck-delivered')->assertSuccessful();

    Event::assertDispatchedTimes(ListingWithdrawn::class, 12);
    Event::assertNotDispatched(ListingWithdrawn::class, fn (ListingWithdrawn $event): bool => $event->number === $open->number);
});
