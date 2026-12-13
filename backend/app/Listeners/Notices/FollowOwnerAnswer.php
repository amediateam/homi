<?php

namespace App\Listeners\Notices;

use App\Enums\NoticeKind;
use App\Enums\OwnerRequestAction;
use App\Events\Requests\RequestAnswered;
use App\Events\Requests\RequestExpired;
use App\Events\Requests\RequestsCancelledByRent;
use App\Jobs\Notices\EditBotNotice;
use App\Models\BotNotice;

final class FollowOwnerAnswer
{
    public function handleAnswered(RequestAnswered $event): void
    {
        self::refreshOwners([$event->requestId]);

        if ($event->action === OwnerRequestAction::Undo) {
            self::refresh(NoticeKind::RequestGiven, [$event->requestId]);
        }
    }

    public function handleExpired(RequestExpired $event): void
    {
        self::refreshOwners([$event->requestId]);
    }

    public function handleRent(RequestsCancelledByRent $event): void
    {
        self::refreshOwners($event->requestIds);
    }

    /** @param list<string> $ids */
    public static function refreshOwners(array $ids, ?int $userId = null, ?int $messageId = null): void
    {
        self::refresh(NoticeKind::RequestNew, $ids, $userId, $messageId);
    }

    /** @param list<string> $ids */
    private static function refresh(NoticeKind $kind, array $ids, ?int $userId = null, ?int $messageId = null): void
    {
        BotNotice::query()->where('kind', $kind)->whereIn('subject', $ids)->where('status', 'sent')
            ->when($userId !== null, fn ($query) => $query->where('user_id', $userId))
            ->when($messageId !== null, fn ($query) => $query->where('message_id', $messageId))
            ->eachById(static function (BotNotice $notice): void {
                EditBotNotice::dispatch($notice->id, $notice->pacingKey())->afterCommit();
            });
    }
}
