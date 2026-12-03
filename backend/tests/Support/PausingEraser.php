<?php

namespace Tests\Support;

use App\Models\User;
use App\Services\Privacy\Contracts\CustomEraser;
use Illuminate\Support\Facades\Config;

/**
 * A `custom` erasure entry for the races of `tests/Pgsql/ErasureRaceTest.php` (WP-47): it waits `erasure.test_pause_ms`
 * inside the erasure's transaction, after the outbox rows, the user and the radars are locked or deleted and before the
 * `users` row goes, so a racing claim or fan-out meets the erasure's locks. Removes nothing.
 */
final class PausingEraser implements CustomEraser
{
    public function erase(User $user): int
    {
        usleep(max(0, Config::integer('erasure.test_pause_ms', 0)) * 1000);

        return 0;
    }
}
