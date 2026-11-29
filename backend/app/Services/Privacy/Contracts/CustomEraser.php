<?php

namespace App\Services\Privacy\Contracts;

use App\Models\User;

/**
 * The callback of a `custom` entry of `config('erasure.tables')` (WP-47): removes the user's rows of its table inside
 * the erasure's transaction, before the `users` row goes, and answers how many it removed.
 */
interface CustomEraser
{
    public function erase(User $user): int;
}
