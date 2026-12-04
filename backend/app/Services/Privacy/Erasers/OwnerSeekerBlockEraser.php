<?php

namespace App\Services\Privacy\Erasers;

use App\Models\OwnerSeekerBlock;
use App\Models\User;
use App\Services\Privacy\Contracts\CustomEraser;

/**
 * The owners' seeker blocks of the user (WP-85, DEC-85): those he set as an owner and those set on him as a seeker.
 */
final class OwnerSeekerBlockEraser implements CustomEraser
{
    public function erase(User $user): int
    {
        $id = $user->getKey();

        return OwnerSeekerBlock::query()->where('owner_id', $id)->orWhere('seeker_id', $id)->delete();
    }
}
