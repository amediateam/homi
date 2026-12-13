<?php

use App\Enums\Identity\BotChatState;
use App\Enums\NoticeKind;
use App\Enums\OwnerHoldReason;
use App\Events\Owner\OwnerListingPublished;
use App\Jobs\Notices\SendBotNotice;
use App\Jobs\Owner\WritePublicPhotos;
use App\Models\OwnerListing;
use App\Models\OwnerModerationAction;
use App\Models\User;
use App\Telegram\Callbacks\CallbackCodec;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Bot\Conversation;
use Tests\Support\NoticeFixtures;
use Tests\Support\Telegram\UpdateFactory;

it('confirms, cancels, and holds a listing, then a same-hour release sends a new live button', function (): void {
    Queue::fake([SendBotNotice::class, WritePublicPhotos::class]);
    $moderator = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID, 'bot_chat_state' => BotChatState::Active]);
    config(['owner.moderator_ids' => [$moderator->telegram_user_id]]);
    $this->freezeTime();
    $listing = OwnerListing::factory()->active()->create();
    $conversation = new Conversation;
    OwnerListingPublished::dispatch($listing->id, $listing->number, 'first');
    $first = Queue::pushed(SendBotNotice::class)->sole();
    NoticeFixtures::send($first->subject, $first->userId, $first->kind, $first->occasion);
    $conversation->captureNotices()->expectNew(null, [['bot.moderation.open'], ['bot.moderation.hold']]);

    $conversation->press('bot.moderation.hold')->expectSilent()
        ->expectKeyboardEdit([['bot.moderation.confirm', 'bot.moderation.cancel']]);
    $conversation->press('bot.moderation.cancel')->expectSilent()
        ->expectKeyboardEdit([['bot.moderation.open'], ['bot.moderation.hold']]);
    $conversation->press('bot.moderation.hold')->expectSilent()
        ->expectKeyboardEdit([['bot.moderation.confirm', 'bot.moderation.cancel']]);
    $conversation->press('bot.moderation.confirm')->expectToast('bot.moderation.held')->expectKeyboardRemoved();
    $conversation->pressData(CallbackCodec::encode('mo', $listing->id, 'hdy'))
        ->expectToast('bot.moderation.already_held')->expectKeyboardRemoved();

    expect($listing->refresh()->hold_reason)->toBe(OwnerHoldReason::Moderator)
        ->and(OwnerModerationAction::query()->sole()->by)->toBe('user:'.$moderator->id);

    $this->artisan('owner:release', ['listing' => $listing->id, '--by' => 'op'])->assertSuccessful();
    $release = Queue::pushed(SendBotNotice::class, fn (SendBotNotice $job) => $job->kind === NoticeKind::OwnerPublished && str_starts_with($job->occasion, 'r'))->sole();
    $this->travel(2)->seconds();
    $conversation->moderationNotice('queued')->expectNew(null, [['bot.moderation.open'], ['bot.moderation.hold']]);
    expect($release->occasion)->toBe('r'.$first->occasion);
});

it('refuses a press by someone outside the current allow-list without editing the copy', function (): void {
    Queue::fake([SendBotNotice::class, WritePublicPhotos::class]);
    config(['owner.moderator_ids' => [UpdateFactory::FIRST_USER_ID + 1]]);
    $listing = OwnerListing::factory()->active()->create();

    (new Conversation)->known()->pressData(CallbackCodec::encode('mo', $listing->id, 'hdy'))
        ->expectAlert('bot.stale.alert')->expectNothing();

    expect($listing->refresh()->held_at)->toBeNull();
});

it('drops only the pressed keyboard for a gone listing', function (): void {
    Queue::fake([SendBotNotice::class, WritePublicPhotos::class]);
    config(['owner.moderator_ids' => [UpdateFactory::FIRST_USER_ID]]);
    $listing = OwnerListing::factory()->active()->create(['withdrawn_at' => now()]);
    (new Conversation)->known()->pressData(CallbackCodec::encode('mo', $listing->id, 'hd'))
        ->expectToast('bot.moderation.erased')->expectKeyboardRemoved()->expectNothing();
});
