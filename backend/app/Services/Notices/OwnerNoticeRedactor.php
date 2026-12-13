<?php

namespace App\Services\Notices;

use App\Enums\NoticeKind;
use App\Enums\RedactionCause;
use App\Jobs\Notices\EraseBotNotice;
use App\Models\BotNotice;
use App\Services\Owner\PersonalWrites;

/**
 * The one redactor of a seeker's text in an owner's chat (WP-89, P17). Every code path that erases a request's texts
 * or deletes `contact_requests` rows calls it inside its own transaction, before the change: each owner's sent
 * `request_new` notice of those requests (or one already `erasing`) becomes an `erasing` tombstone with its cause and
 * the time the redaction started, and `EraseBotNotice` is dispatched after the commit. `erased` is never turned back
 * into `pruned`, so an erasure keeps its wording when retention meets the same row. A notice without a message id
 * (`unknown`) has nothing to edit and is left to retention.
 */
final class OwnerNoticeRedactor
{
    /**
     * @param  list<string>  $requestIds
     * @param  int|null  $alsoLockNoticesFor  account erasure subsequently deletes or detaches these notices
     * @return int how many notices are being redacted
     */
    public function forRequests(array $requestIds, RedactionCause $cause, ?int $alsoLockNoticesFor = null): int
    {
        $requests = array_fill_keys($requestIds, true);
        $candidates = BotNotice::query()->where('kind', NoticeKind::RequestNew)
            ->whereIn('status', ['sent', BotNotice::ERASING])->whereNotNull('chat_id')->whereNotNull('message_id');
        $noticeIds = $alsoLockNoticesFor === null ? [] : BotNotice::query()->where('user_id', $alsoLockNoticesFor)->pluck('id')->all();

        foreach (array_chunk(array_keys($requests), 500) as $ids) {
            array_push($noticeIds, ...(clone $candidates)->whereIn('subject', $ids)->pluck('id')->all());
        }

        $noticeIds = array_unique($noticeIds);
        sort($noticeIds, SORT_STRING);
        $count = 0;

        foreach (array_chunk($noticeIds, 500) as $ids) {
            $notices = BotNotice::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();

            foreach ($notices as $notice) {
                if (! isset($requests[$notice->subject]) || $notice->kind !== NoticeKind::RequestNew
                    || ! in_array($notice->status, ['sent', BotNotice::ERASING], true)
                    || $notice->chat_id === null || $notice->message_id === null) {
                    continue;
                }

                $notice->forceFill([
                    'status' => BotNotice::ERASING,
                    'redaction_cause' => $notice->redaction_cause === RedactionCause::Erased ? RedactionCause::Erased : $cause,
                    'redaction_started_at' => $notice->redaction_started_at ?? now(),
                ]);
                PersonalWrites::run(fn (): bool => $notice->save());
                EraseBotNotice::dispatch($notice->id, $notice->pacingKey())->afterCommit();
                $count++;
            }
        }

        return $count;
    }
}
