<?php

use App\Enums\OwnerHoldReason;
use App\Enums\OwnerListingStatus;
use App\Jobs\Owner\WritePublicPhotos;
use App\Models\OwnerCheckResult;
use App\Models\OwnerListing;
use App\Telegram\Keyboards\ListingCardKeyboard;
use Illuminate\Support\Facades\Queue;
use Laravel\Pennant\Feature;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

it('holds a live native listing when presses on its card cross the agent threshold', function (): void {
    config(['owner.public' => true, 'bot.dev010' => true]);
    Feature::globally()->activate('source.listings.card', ['everyone' => 'legacy']);
    Queue::fake([WritePublicPhotos::class]);
    FakeBotApi::install();
    $listing = OwnerListing::factory()->active()->withPhone()->create();
    $updates = new UpdateFactory;
    $press = ListingCardKeyboard::data($listing->number, 'ag', '1');

    foreach (range(0, 2) as $offset) {
        $telegramId = UpdateFactory::FIRST_USER_ID + $offset;
        $updates->fromUser($telegramId, username: 'test_voter', premium: true)->known()
            ->forceFill(['has_photo' => true])->save();
        $updates->post($updates->callback($press, 300))->assertOk();
        if ($offset < 2) {
            expect($listing->refresh()->held_at)->toBeNull();
        }
    }

    expect($listing->refresh()->hold_reason)->toBe(OwnerHoldReason::VotesAgent)
        ->and($listing->status)->toBe(OwnerListingStatus::Active)
        ->and(OwnerCheckResult::query()->where('owner_listing_id', $listing->id)->sole()->only(['signal', 'counts']))
        ->toBe(['signal' => 'votes_agent', 'counts' => ['voters' => 3, 'weight' => 6]]);
});
