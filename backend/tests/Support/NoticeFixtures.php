<?php

namespace Tests\Support;

use App\Enums\Identity\BotChatState;
use App\Enums\NoticeKind;
use App\Jobs\Notices\EditBotNotice;
use App\Jobs\Notices\SendBotNotice;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\User;

final class NoticeFixtures
{
    public static function request(?int $ownerTelegramId = null): ContactRequest
    {
        $owner = User::factory()->telegram()->create([
            'bot_chat_state' => BotChatState::Active,
            ...($ownerTelegramId !== null ? ['telegram_user_id' => $ownerTelegramId] : []),
        ]);
        $seeker = User::factory()->telegram()->create(['bot_chat_state' => BotChatState::Active]);
        $listing = OwnerListing::factory()->for($owner)->active()->create();

        return ContactRequest::factory()->on($listing)->for($seeker, 'seeker')->create();
    }

    public static function send(string $subject, int $userId, NoticeKind $kind = NoticeKind::RequestNew, string $occasion = ''): SendBotNotice
    {
        $job = (new SendBotNotice($kind, $subject, $occasion, $userId))->withFakeQueueInteractions();
        $job->middleware()[0]->handle($job, static fn (SendBotNotice $job) => app()->call([$job, 'handle']));

        return $job;
    }

    public static function edit(EditBotNotice $job): void
    {
        $job->withFakeQueueInteractions();
        $job->middleware()[1]->handle($job, static fn (EditBotNotice $job) => app()->call([$job, 'handle']));
    }
}
