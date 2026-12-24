<?php

namespace Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue as QueueDriver;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PDOException;

/**
 * Runs a job through the `database` queue and `queue:work`, whose one attempt fails (WP-70, `FailedJobLeakTest`), and
 * gives the rows of `failed_jobs`. The fault is a query of the job itself, refused as the database would refuse it: a
 * `QueryException` with the statement and its bindings. Each run is rolled back with a savepoint, so one job can fail
 * at each of its queries in turn.
 */
final class LeakFailedJobs
{
    private const string SAVEPOINT = 'leak_failed_job';

    /** The queries of the running job so far; null while no job runs. */
    private ?int $seen = null;

    private int $failAt = 0;

    /** The statement that was refused in the last run. */
    public ?string $refused = null;

    public function __construct()
    {
        config(['queue.default' => 'database']);
        DB::connection()->beforeExecuting($this->refuse(...));
        Event::listen(JobProcessing::class, function (): void {
            $this->seen = 0;
        });
        Event::listen([JobProcessed::class, JobExceptionOccurred::class, JobFailed::class], function (): void {
            $this->seen = null;
        });
    }

    /**
     * The failed rows of one run whose `$failAt`-th query is refused (0 refuses none).
     *
     * @return list<object>
     */
    public function run(ShouldQueue $job, int $failAt): array
    {
        $this->failAt = $failAt;
        $this->refused = null;

        foreach (array_unique([config()->string('cache.default'), config()->string('telegram.conversation.store')]) as $store) {
            Cache::store($store)->flush();
        }

        DB::connection()->getPdo()->exec('SAVEPOINT '.self::SAVEPOINT);
        QueueDriver::createPayloadUsing(fn (): array => ['maxTries' => 1, 'maxExceptions' => 1, 'retryUntil' => null, 'delay' => null]);

        try {
            $queue = $job->queue ?? 'default';
            Queue::connection('database')->pushOn($queue, clone $job);
            QueueDriver::createPayloadUsing(null);
            Artisan::call('queue:work', ['connection' => 'database', '--queue' => $queue, '--once' => true, '--sleep' => 0]);

            return DB::table('failed_jobs')->get()->all();
        } finally {
            $this->seen = null;
            QueueDriver::createPayloadUsing(null);
            DB::connection()->getPdo()->exec('ROLLBACK TO SAVEPOINT '.self::SAVEPOINT);
        }
    }

    /** @param array<array-key, mixed> $bindings */
    private function refuse(string $sql, array $bindings, Connection $connection): void
    {
        if ($this->seen === null || $this->refused !== null || preg_match('/\b(jobs|failed_jobs)\b/', $sql) === 1 || ++$this->seen !== $this->failAt) {
            return;
        }

        $this->refused = $sql;
        $failure = new PDOException('SQLSTATE[HY000]: General error: simulated failure');
        $failure->errorInfo = ['HY000', 7, 'simulated failure'];

        throw new QueryException((string) $connection->getName(), $sql, $connection->prepareBindings($bindings), $failure);
    }
}
