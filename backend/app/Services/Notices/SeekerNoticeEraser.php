<?php

namespace App\Services\Notices;

use App\Enums\RedactionCause;
use App\Models\ContactRequest;
use App\Models\User;

/**
 * The seeker's side of a user's erasure (N9, P17): runs in the erasure transaction, inside `ContactRequestEraser`
 * before it deletes the requests, and redacts every owner's notice of the seeker's requests with the cause `erased`.
 * The owner's side runs earlier, in `BotNoticeEraser`.
 */
final readonly class SeekerNoticeEraser
{
    public function __construct(private OwnerNoticeRedactor $redactor) {}

    public function erase(User $seeker): void
    {
        /** @var list<string> $requests */
        $requests = ContactRequest::query()->where('seeker_id', $seeker->id)->orderBy('id')->lockForUpdate()->pluck('id')->all();

        $this->redactor->forRequests($requests, RedactionCause::Erased);
    }
}
