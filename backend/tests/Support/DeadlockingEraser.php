<?php

namespace Tests\Support;

use App\Models\User;
use App\Services\Privacy\Contracts\CustomEraser;
use PDOException;

/**
 * A `custom` erasure entry for `tests/Pgsql/ErasureRaceTest.php` (WP-47): it fails like a deadlock victim of PostgreSQL
 * (SQLSTATE 40P01, "deadlock detected") the next `$failures` times it runs, inside the erasure's transaction, so the
 * retry of `ErasureService` is exercised without staging a real cycle. Removes nothing.
 */
final class DeadlockingEraser implements CustomEraser
{
    public static int $failures = 0;

    public static int $runs = 0;

    public function erase(User $user): int
    {
        self::$runs++;

        if (self::$failures > 0) {
            self::$failures--;
            $failure = new PDOException('SQLSTATE[40P01]: Deadlock detected: 7 ERROR:  deadlock detected');
            $failure->errorInfo = ['40P01', 7, 'ERROR:  deadlock detected'];

            throw $failure;
        }

        return 0;
    }
}
