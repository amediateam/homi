<?php

namespace App\Services\Notices;

use App\Enums\NoticeKind;
use App\Jobs\Notices\EraseBotNotice;
use App\Models\BotNotice;
use App\Models\ContactRequest;
use App\Models\User;

final class SeekerNoticeEraser
{
    /** Runs in the erasure transaction, before ContactRequestEraser deletes the subjects. */
    public function erase(User $seeker): void
    {
        $requests = ContactRequest::query()->where('seeker_id', $seeker->id)->orderBy('id')->lockForUpdate()->pluck('id');

        foreach ($requests->chunk(500) as $ids) {
            $notices = BotNotice::query()->where('kind', NoticeKind::RequestNew)->whereIn('subject', $ids)
                ->where('status', 'sent')->whereNotNull('message_id')->lockForUpdate()->get();
            foreach ($notices as $notice) {
                $notice->update(['status' => BotNotice::ERASING]);
                EraseBotNotice::dispatch($notice->id, $notice->user_id)->afterCommit();
            }
        }
    }
}
