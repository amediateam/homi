<?php

namespace Tests\Support\Bot;

use App\Enums\Identity\BotChatState;
use App\Enums\OwnerHoldReason;
use App\Events\Owner\OwnerListingEdited;
use App\Events\Owner\OwnerListingPublished;
use App\Jobs\Notices\SendBotNotice;
use App\Jobs\Owner\WritePublicPhotos;
use App\Models\OwnerListing;
use App\Services\Identity\UserResolver;
use App\Services\Owner\OwnerModeration;
use Illuminate\Support\Facades\Queue;
use Tests\Support\NoticeFixtures;

final class ModerationNoticeScene
{
    public function run(string $action, int $telegramId, string $locale): void
    {
        if ($action !== 'queued') {
            Queue::fake([SendBotNotice::class, WritePublicPhotos::class]);
            $user = app(UserResolver::class)->fromBotUpdate($telegramId, $locale, false, false);
            $user->forceFill(['bot_chat_state' => BotChatState::Active])->save();
            config(['owner.moderator_ids' => [$telegramId]]);
            $listing = OwnerListing::factory()->active()->create(['number' => 10000089]);

            match ($action) {
                'published' => OwnerListingPublished::dispatch($listing->id, $listing->number, 'first'),
                'held' => app(OwnerModeration::class)->hold($listing, OwnerHoldReason::VotesAgent, 'system', ['voters' => 3, 'weight' => 3.5]),
                'edited' => OwnerListingEdited::dispatch($listing->id, ['description']),
            };
        }

        $job = Queue::pushed(SendBotNotice::class)->last();
        NoticeFixtures::send($job->subject, $job->userId, $job->kind, $job->occasion);
    }
}
