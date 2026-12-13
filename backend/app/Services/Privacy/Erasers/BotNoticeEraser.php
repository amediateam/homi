<?php

namespace App\Services\Privacy\Erasers;

use App\Enums\RedactionCause;
use App\Models\BotNotice;
use App\Models\ContactRequest;
use App\Models\OwnerListing;
use App\Models\User;
use App\Services\Notices\OwnerNoticeRedactor;
use App\Services\Owner\PersonalWrites;
use App\Services\Privacy\Contracts\CustomEraser;

/**
 * The `bot_notices` of an erased user (WP-89, P18). It runs before `contact_requests` in the registry: first the
 * requests the user owns or sent are locked together by id, then their notices are redacted. All the user's notices
 * and the moderation copies of his listings are locked in the same order. His rows are deleted except
 * the `erasing` tombstones. A tombstone keeps its chat and message ids until `EraseBotNotice` edits the
 * message; the foreign key sets its `user_id` to null when the `users` row goes. The receipt counts the deleted rows.
 */
final readonly class BotNoticeEraser implements CustomEraser
{
    public function __construct(private OwnerNoticeRedactor $redactor) {}

    public function erase(User $user): int
    {
        $id = $user->getKey();

        return PersonalWrites::run(function () use ($id): int {
            /** @var list<string> $requests */
            $requests = ContactRequest::query()->where('owner_id', $id)->orWhere('seeker_id', $id)
                ->orderBy('id')->lockForUpdate()->pluck('id')->all();
            /** @var list<string> $listings */
            $listings = OwnerListing::query()->where('user_id', $id)->pluck('id')->all();
            $this->redactor->forRequests($requests, RedactionCause::Erased, alsoLockNoticesFor: (int) $id, listingIds: $listings);

            return BotNotice::query()->where('user_id', $id)->where('status', '!=', BotNotice::ERASING)->delete();
        });
    }
}
