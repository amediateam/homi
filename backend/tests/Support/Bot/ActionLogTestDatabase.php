<?php

namespace Tests\Support\Bot;

use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;

final class ActionLogTestDatabase
{
    /** Ignore only RefreshDatabase's isolation transaction in the facade's transaction-level check. */
    public static function ignoreTestTransaction(): void
    {
        $connection = DB::connection();
        $baseline = $connection->transactionLevel();
        $manager = Mockery::mock(DB::getFacadeRoot());
        $manager->shouldReceive('transactionLevel')->andReturnUsing(
            static fn (): int => $connection->transactionLevel() - $baseline,
        );
        DB::swap($manager);
    }

    public static function await(string $path): void
    {
        $deadline = microtime(true) + 10;

        while (! is_file($path)) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('The other action-log worker did not reach its rendezvous.');
            }
            usleep(10_000);
            clearstatcache(true, $path);
        }
    }
}
