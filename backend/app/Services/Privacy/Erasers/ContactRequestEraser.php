<?php

namespace App\Services\Privacy\Erasers;

use App\Models\ContactRequest;
use App\Models\User;
use App\Services\Owner\PersonalWrites;
use App\Services\Privacy\Contracts\CustomEraser;

/**
 * Deletes the user's requests after BotNoticeEraser has locked them and redacted both the owner's and seeker's sides.
 * The registry runs this before the owner listings and the user row, whose foreign keys also cascade.
 */
final class ContactRequestEraser implements CustomEraser
{
    public function erase(User $user): int
    {
        $id = $user->getKey();

        return PersonalWrites::run(fn (): int => ContactRequest::query()->where('seeker_id', $id)->orWhere('owner_id', $id)->delete());
    }
}
