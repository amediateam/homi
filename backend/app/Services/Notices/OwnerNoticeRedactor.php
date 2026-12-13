<?php

namespace App\Services\Notices;

use App\Enums\NoticeKind;
use App\Enums\RedactionCause;
use App\Jobs\Notices\EraseBotNotice;
use App\Models\BotNotice;
use App\Services\Owner\PersonalWrites;

/**
 * Turns copies into durable tombstones inside the caller's transaction, after taking its request locks.
 * Erasure also locks the recipient's other notices because deleting the account touches those rows.
 */
final class OwnerNoticeRedactor
{
    /**
     * @param  list<string>  $requestIds
     * @param  list<string>  $listingIds  the listings of an account being erased
     */
    public function forRequests(array $requestIds, RedactionCause $cause, ?int $alsoLockNoticesFor = null, array $listingIds = []): int
    {
        return $this->redact($requestIds, $listingIds, $cause, $alsoLockNoticesFor);
    }

    public function forListing(string $listingId, RedactionCause $cause): int
    {
        return $this->redact([], [$listingId], $cause, null);
    }

    /**
     * @param  list<string>  $requestIds
     * @param  list<string>  $listingIds
     */
    private function redact(array $requestIds, array $listingIds, RedactionCause $cause, ?int $recipient): int
    {
        $requests = array_fill_keys($requestIds, true);
        $listings = array_fill_keys($listingIds, true);
        $requestCopies = BotNotice::query()->where('kind', NoticeKind::RequestNew)
            ->whereIn('status', ['sent', BotNotice::ERASING])->whereNotNull('chat_id')->whereNotNull('message_id');
        $listingCopies = BotNotice::query()->whereIn('kind', NoticeKind::MODERATION)
            ->whereIn('status', ['sent', 'unknown', BotNotice::ERASING]);
        $noticeIds = $recipient === null ? [] : BotNotice::query()->where('user_id', $recipient)->pluck('id')->all();

        foreach (array_chunk($requestIds, 500) as $ids) {
            array_push($noticeIds, ...(clone $requestCopies)->whereIn('subject', $ids)->pluck('id')->all());
        }
        foreach (array_chunk($listingIds, 500) as $ids) {
            array_push($noticeIds, ...(clone $listingCopies)->whereIn('subject', $ids)->pluck('id')->all());
        }

        $noticeIds = array_unique($noticeIds);
        sort($noticeIds, SORT_STRING);
        $count = 0;

        foreach (array_chunk($noticeIds, 500) as $ids) {
            $notices = BotNotice::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get();

            foreach ($notices as $notice) {
                $requestCopy = isset($requests[$notice->subject]) && $notice->kind === NoticeKind::RequestNew
                    && in_array($notice->status, ['sent', BotNotice::ERASING], true)
                    && $notice->chat_id !== null && $notice->message_id !== null;
                $moderationCopy = $notice->kind->isModeration()
                    && (isset($listings[$notice->subject]) || ($recipient !== null && $notice->user_id === $recipient))
                    && in_array($notice->status, ['sent', 'unknown', BotNotice::ERASING], true);

                if (! $requestCopy && ! $moderationCopy) {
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
