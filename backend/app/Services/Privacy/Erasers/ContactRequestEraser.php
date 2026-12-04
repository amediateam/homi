<?php

namespace App\Services\Privacy\Erasers;

use App\Models\ContactRequest;
use App\Models\User;
use App\Services\Owner\PersonalWrites;
use App\Services\Privacy\Contracts\CustomEraser;

/**
 * The contact requests of the user (WP-85): those he sent as a seeker and those on his owner listings, with the
 * seekers' names and messages they hold; before `owner_listings` and `users`, whose foreign keys would cascade as well.
 */
final class ContactRequestEraser implements CustomEraser
{
    public function erase(User $user): int
    {
        $id = $user->getKey();

        return PersonalWrites::run(fn (): int => ContactRequest::query()->where('seeker_id', $id)->orWhere('owner_id', $id)->delete());
    }
}
