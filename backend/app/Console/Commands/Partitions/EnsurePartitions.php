<?php

namespace App\Console\Commands\Partitions;

use App\Services\Analytics\PartitionManager;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * `partitions:ensure` (WP-47), scheduled daily at 03:50 Asia/Tashkent on one server without overlapping: creates the
 * missing monthly partitions of every table of `config/partitions.php`, for the current UTC month and its
 * `months_ahead` months after it (`PartitionManager::ensure()`). Nothing on SQLite. A failure (a lock not granted in
 * 5 s, a leftover table of a wanted month's name) exits non-zero after the other tables; the next day's run retries.
 */
#[Signature('partitions:ensure')]
#[Description('Create the missing monthly partitions of the partitioned tables, the current month and the months ahead')]
class EnsurePartitions extends Command
{
    public function handle(PartitionManager $partitions): int
    {
        $status = self::SUCCESS;

        foreach ($this->tables() as $table => $settings) {
            try {
                $created = $partitions->ensure($table, $settings['months_ahead']);
            } catch (Throwable $exception) {
                report($exception);
                $this->components->error("{$table}: {$exception->getMessage()}");
                $status = self::FAILURE;

                continue;
            }

            $this->components->info($created === []
                ? "{$table}: no partition to create."
                : "{$table}: created ".implode(', ', $created).'.');
        }

        return $status;
    }

    /**
     * @return array<string, array{months_ahead: int, retention_days: int}>
     */
    private function tables(): array
    {
        /** @var array<string, array{months_ahead: int, retention_days: int}> */
        return Config::array('partitions.tables');
    }
}
