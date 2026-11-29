<?php

namespace Tests\Support;

use App\Services\Analytics\PartitionManager;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * The partitions of a frozen moment (WP-47, review fix round 1, P-L5). The migration creates the action log's partitions
 * of the real month and three ahead; a test that freezes a fixed date and writes the log (a contact disclosure's
 * `contact_disclosed` row) calls `cover()` with that moment, so on PostgreSQL its month exists whatever month the suite
 * runs in. Inside the test's transaction the partition is rolled back with it. On SQLite there are no partitions and
 * nothing happens.
 */
final class ActionLogPartitions
{
    public static function cover(CarbonInterface $moment): void
    {
        if (DB::getDriverName() === 'pgsql') {
            app(PartitionManager::class)->ensure('user_action_log', 0, CarbonImmutable::instance($moment));
        }
    }
}
