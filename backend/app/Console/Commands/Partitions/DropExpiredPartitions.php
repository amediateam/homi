<?php

namespace App\Console\Commands\Partitions;

use App\Services\Analytics\PartitionManager;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Throwable;

/**
 * `partitions:drop-expired` (WP-47), scheduled daily at 04:20 Asia/Tashkent on one server without overlapping: drops
 * the partitions of every table of `config/partitions.php` whose upper bound is older than `retention_days` days
 * (`PartitionManager::dropExpired()`: detached `CONCURRENTLY`, then dropped). On SQLite it deletes the rows older than
 * that instead. A failure exits non-zero after the other tables; the next day's run retries, and finishes a detach left
 * pending.
 */
#[Signature('partitions:drop-expired')]
#[Description('Drop the monthly partitions older than their retention (on SQLite, delete the old rows)')]
class DropExpiredPartitions extends Command
{
    public function handle(PartitionManager $partitions): int
    {
        $status = self::SUCCESS;

        foreach ($this->tables() as $table => $settings) {
            try {
                $dropped = $partitions->dropExpired($table, $settings['retention_days']);
            } catch (Throwable $exception) {
                report($exception);
                $this->components->error("{$table}: {$exception->getMessage()}");
                $status = self::FAILURE;

                continue;
            }

            $this->components->info(match (true) {
                $dropped['partitions'] !== [] => "{$table}: dropped ".implode(', ', $dropped['partitions']).'.',
                $dropped['rows'] > 0 => "{$table}: deleted {$dropped['rows']} rows.",
                default => "{$table}: nothing has expired.",
            });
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
