<?php

namespace App\Services\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * The monthly partitions of the tables of `config/partitions.php` (WP-47), each partitioned on PostgreSQL by
 * `RANGE (created_at)` into one partition per UTC month named `<table>_y2026m11`, bounded at
 * `2026-11-01 00:00:00+00` (inclusive) and `2026-12-01 00:00:00+00` (exclusive). The migration of a table and
 * `partitions:ensure` create them ahead; `partitions:drop-expired` drops the old ones. Nothing else creates a
 * partition: a writer never does.
 *
 * There is no DEFAULT partition. A row whose month has no partition fails its insert with SQLSTATE 23514
 * ("no partition of relation … found for row"): the write fails loudly, never into a partition nothing drops. A
 * DEFAULT partition would keep such rows, but it is never dropped by month (its rows outlive the retention), a
 * month cannot be attached while the DEFAULT holds rows of it (they must be moved first, under a lock on the
 * DEFAULT), every attach scans it, and `DETACH … CONCURRENTLY` refuses to run while one exists. With the current
 * month and `months_ahead` (3) more created daily, a refused write needs the daily command to fail for about three
 * months.
 *
 * Locks (observed on PostgreSQL 18.7 unless marked as from the PostgreSQL documentation):
 *
 * - creating: `CREATE TABLE … PARTITION OF` takes ACCESS EXCLUSIVE on the parent, so a partition is created as a
 *   standalone table (`LIKE` the parent, with a CHECK of its bounds so the attach need not scan it, as the
 *   documentation advises) and attached with `ATTACH PARTITION`, which takes SHARE UPDATE EXCLUSIVE on the parent:
 *   reads and writes go on. The attach builds the parent's partitioned indexes on the new, empty table. It runs in one
 *   transaction under an advisory lock per table and `lock_timeout` 5 s, so it may run inside the migration's
 *   transaction;
 * - dropping: `DROP TABLE` of an attached partition takes ACCESS EXCLUSIVE on the parent and would queue every write
 *   behind any long read of the log, so a partition is first detached with `DETACH PARTITION … CONCURRENTLY` (SHARE
 *   UPDATE EXCLUSIVE on the parent, per the documentation) and then dropped alone. While the detach waits for an open
 *   transaction that read the parent, inserts into the parent go on; `lock_timeout` (5 s) bounds that wait, and the
 *   timed-out detach leaves the partition "detach pending", which the next run completes with `… FINALIZE` (a second
 *   `CONCURRENTLY` is refused). `CONCURRENTLY` cannot run inside a transaction block: `dropExpired()` refuses to drop
 *   while one is open. A table detached but not dropped (the process died in between) is dropped by the next run
 *   when its month has expired.
 *
 * Every partition change needs the owner of the parent table: the role that runs the scheduler must own it.
 *
 * On any other driver (SQLite in the tests) there are no partitions: `ensure()` does nothing and `dropExpired()`
 * deletes the rows older than the cutoff.
 */
class PartitionManager
{
    /** The partition key of every partitioned table. */
    public const string COLUMN = 'created_at';

    /** How long a partition change waits for its lock on the parent before it fails (and runs again the next day). */
    private const string LOCK_TIMEOUT = '5s';

    /** PostgreSQL's longest identifier, in bytes. */
    private const int MAX_IDENTIFIER = 63;

    /**
     * Create the missing partitions of the current UTC month and the `$monthsAhead` months after it. A second run
     * creates nothing.
     *
     * @return list<string> the partitions created
     */
    public function ensure(string $table, int $monthsAhead, ?CarbonImmutable $now = null): array
    {
        $this->assertTable($table);

        if ($monthsAhead < 0) {
            throw new InvalidArgumentException('The months ahead cannot be negative.');
        }

        if (! $this->partitioned()) {
            return [];
        }

        $first = ($now ?? CarbonImmutable::now())->utc()->startOfMonth();
        $created = [];

        for ($month = 0; $month <= $monthsAhead; $month++) {
            $from = $first->addMonthsNoOverflow($month);

            if ($this->create($table, $from)) {
                $created[] = self::partitionName($table, $from);
            }
        }

        return $created;
    }

    /**
     * Drop the partitions whose upper bound is older than now minus `$days` days: every row they held is older than
     * that. The current and future partitions are never dropped. On a driver without partitions, delete the rows
     * older than now minus `$days` days instead.
     *
     * @return array{partitions: list<string>, rows: int} the partitions dropped, or the rows deleted
     */
    public function dropExpired(string $table, int $days, ?CarbonImmutable $now = null): array
    {
        $this->assertTable($table);

        if ($days < 1) {
            throw new InvalidArgumentException('The retention must be at least one day.');
        }

        $now = ($now ?? CarbonImmutable::now())->utc();
        $cutoff = $now->subDays($days);

        if (! $this->partitioned()) {
            return ['partitions' => [], 'rows' => DB::table($table)->where(self::COLUMN, '<', $cutoff)->delete()];
        }

        $expired = array_values(array_filter(
            $this->children($table),
            fn (array $child): bool => $child['to']->lessThan($cutoff) && $child['to']->lessThanOrEqualTo($now->startOfMonth()),
        ));

        if ($expired === []) {
            return ['partitions' => [], 'rows' => 0];
        }

        if (DB::transactionLevel() > 0) {
            throw new LogicException('Expired partitions are detached CONCURRENTLY, which cannot run inside a transaction.');
        }

        foreach ($expired as $child) {
            $this->drop($table, $child);
        }

        return ['partitions' => array_column($expired, 'name'), 'rows' => 0];
    }

    /**
     * The partitions attached to the table, ordered by month, with their bounds (from their names).
     *
     * @return list<array{name: string, from: CarbonImmutable, to: CarbonImmutable}>
     */
    public function partitions(string $table): array
    {
        $this->assertTable($table);

        if (! $this->partitioned()) {
            return [];
        }

        return array_values(array_map(
            fn (array $child): array => ['name' => $child['name'], 'from' => $child['from'], 'to' => $child['to']],
            array_filter($this->children($table), fn (array $child): bool => $child['attached']),
        ));
    }

    /** The name of the table's partition of the UTC month that holds the moment: `user_action_log_y2026m11`. */
    public static function partitionName(string $table, CarbonImmutable $moment): string
    {
        return $table.'_'.$moment->utc()->format('\yY\mm');
    }

    /** Whether the default connection partitions its tables (PostgreSQL). */
    private function partitioned(): bool
    {
        return DB::getDriverName() === 'pgsql';
    }

    /**
     * Only the tables of `config/partitions.php` reach SQL, and only names of lower-case letters and underscores
     * short enough to leave room for the month suffix.
     */
    private function assertTable(string $table): void
    {
        if (preg_match('/^[a-z_]+$/', $table) !== 1 || strlen(self::partitionName($table, CarbonImmutable::now())) > self::MAX_IDENTIFIER) {
            throw new InvalidArgumentException("[{$table}] is not a valid partitioned table name.");
        }

        if (! is_array(Config::get("partitions.tables.{$table}"))) {
            throw new InvalidArgumentException("[{$table}] is not listed in config/partitions.php.");
        }
    }

    /**
     * Create and attach the partition of the month starting at `$from`, unless the table already has it attached. A
     * table of that name left detached fails the create loudly instead of being taken for the partition.
     *
     * @return bool whether it was created
     */
    private function create(string $table, CarbonImmutable $from): bool
    {
        $name = self::partitionName($table, $from);
        $lower = $from->format('Y-m-d H:i:s').'+00';
        $upper = $from->addMonthNoOverflow()->format('Y-m-d H:i:s').'+00';
        $column = self::COLUMN;

        return DB::transaction(function () use ($table, $name, $lower, $upper, $column): bool {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['partitions:'.$table]);

            if (in_array($name, array_column($this->partitions($table), 'name'), true)) {
                return false;
            }

            DB::statement("set local lock_timeout = '".self::LOCK_TIMEOUT."'");
            DB::statement("create table \"{$name}\" (like \"{$table}\" including defaults including constraints)");
            DB::statement("alter table \"{$name}\" add constraint \"{$name}_bound\" check (\"{$column}\" >= '{$lower}' and \"{$column}\" < '{$upper}')");
            DB::statement("alter table \"{$table}\" attach partition \"{$name}\" for values from ('{$lower}') to ('{$upper}')");
            DB::statement("alter table \"{$name}\" drop constraint \"{$name}_bound\"");

            return true;
        });
    }

    /**
     * Detach the partition without blocking the parent's writes, then drop it.
     *
     * @param  array{name: string, attached: bool, detach_pending: bool}  $child
     */
    private function drop(string $table, array $child): void
    {
        $name = $child['name'];
        /** @var object{value: string} $previous */
        $previous = DB::selectOne("select current_setting('lock_timeout') as value");
        DB::select("select set_config('lock_timeout', ?, false)", [self::LOCK_TIMEOUT]);

        try {
            if ($child['detach_pending']) {
                DB::statement("alter table \"{$table}\" detach partition \"{$name}\" finalize");
            } elseif ($child['attached']) {
                DB::statement("alter table \"{$table}\" detach partition \"{$name}\" concurrently");
            }

            DB::statement("drop table \"{$name}\"");
        } finally {
            DB::select("select set_config('lock_timeout', ?, false)", [$previous->value]);
        }
    }

    /**
     * The tables of the current schema named as the table's partitions — attached, detach pending, or detached and
     * left behind — with the bounds their names give.
     *
     * @return list<array{name: string, attached: bool, detach_pending: bool, from: CarbonImmutable, to: CarbonImmutable}>
     */
    private function children(string $table): array
    {
        $rows = DB::select(<<<'SQL'
            select c.relname as name, i.inhrelid is not null as attached, coalesce(i.inhdetachpending, false) as detach_pending
            from pg_class c
            join pg_namespace n on n.oid = c.relnamespace and n.nspname = current_schema()
            left join pg_inherits i on i.inhrelid = c.oid
            where c.relkind = 'r'
              and c.relname ~ ?
              and (i.inhparent is null or i.inhparent = (select p.oid from pg_class p where p.relname = ? and p.relnamespace = n.oid))
            order by c.relname
            SQL, ['^'.$table.'_y[0-9]{4}m(0[1-9]|1[0-2])$', $table]);

        $children = [];

        foreach ($rows as $row) {
            /** @var object{name: string, attached: bool, detach_pending: bool} $row */
            $from = CarbonImmutable::createFromFormat('!Y-m-d', substr($row->name, -7, 4).'-'.substr($row->name, -2).'-01', 'UTC');

            if (! $from instanceof CarbonImmutable) {
                continue;
            }

            $children[] = [
                'name' => $row->name,
                'attached' => $row->attached,
                'detach_pending' => $row->detach_pending,
                'from' => $from,
                'to' => $from->addMonthNoOverflow(),
            ];
        }

        return $children;
    }
}
