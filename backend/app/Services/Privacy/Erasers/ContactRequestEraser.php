<?php

namespace App\Services\Privacy\Erasers;

use App\Models\ContactRequest;
use App\Models\User;
use App\Services\Notices\SeekerNoticeEraser;
use App\Services\Owner\PersonalWrites;
use App\Services\Privacy\Contracts\CustomEraser;

/**
 * The contact requests of the user (WP-85): those he sent as a seeker and those on his owner listings, with the
 * seekers' names and messages they hold. SeekerNoticeEraser runs inside this eraser before request deletion and redacts
 * the owners' notices of the seeker's requests; the notices in the user's own chat as an owner were redacted earlier by
 * `BotNoticeEraser` (P17, P18). This runs before `owner_listings` and `users`, whose foreign keys would cascade as well.
 */
final readonly class ContactRequestEraser implements CustomEraser
{
    public function __construct(private SeekerNoticeEraser $notices) {}

    public function erase(User $user): int
    {
        $id = $user->getKey();

        return PersonalWrites::run(function () use ($user, $id): int {
            $this->notices->erase($user);

            return ContactRequest::query()->where('seeker_id', $id)->orWhere('owner_id', $id)->delete();
        });
    }
}
