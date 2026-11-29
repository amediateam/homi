<?php

namespace Tests\Support;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;

/**
 * A database failure as PDO raises it, for the tests of WP-46: the SQLSTATE in `errorInfo[0]`, where `pdo_pgsql`
 * puts it, and a deadlock's message as PostgreSQL words it (Laravel turns a deadlock inside a nested transaction into
 * its `DeadlockException`, whose previous exception is this one), or the words given — such as pdo_pgsql's `General
 * error: 7 server closed the connection unexpectedly` under `HY000`, a dropped connection Laravel tells by its words.
 * `onPairRead()` makes the read of a pair's user in the fan-out (`select "id" from "users"` inside a transaction) throw
 * it, as a lost connection or a deadlock there would; `$thrown` counts the throws and `$times` caps them.
 */
final class SimulatedQueryFailure
{
    public int $thrown = 0;

    public function __construct(public readonly string $state, public int $times, public readonly ?string $words = null) {}

    public static function of(string $state, ?string $words = null): QueryException
    {
        $words ??= $state === '40P01' ? 'deadlock detected' : 'simulated failure';
        $pdo = new PDOException("SQLSTATE[{$state}]: {$words}");
        $pdo->errorInfo = [$state, 7, $words];

        return new QueryException('sqlite', 'select 1', [], $pdo);
    }

    public static function onPairRead(string $state, int $times = PHP_INT_MAX, ?string $words = null): self
    {
        $failure = new self($state, $times, $words);

        DB::listen(function (QueryExecuted $query) use ($failure): void {
            if ($failure->thrown < $failure->times && DB::transactionLevel() > 0 && str_starts_with($query->sql, 'select "id" from "users"')) {
                $failure->thrown++;

                throw self::of($failure->state, $failure->words);
            }
        });

        return $failure;
    }
}
