<?php

use App\Models\ActionLogEntry;
use App\Services\Analytics\PartitionManager;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * WP-47, stage A1: the monthly partitions of `user_action_log` on PostgreSQL. The group truncates rows between tests
 * but never restores the schema, so every test that makes or drops partitions puts the migration's set back afterwards:
 * the current UTC month (of the real clock) and the three after it, nothing else. A test the group skips (no
 * PostgreSQL) never booted the application, and has nothing to put back.
 */

/** The partitions the migration leaves: the current UTC month of the real clock and the three after it. */
function migratedPartitions(): array
{
    $first = CarbonImmutable::now()->utc()->startOfMonth();

    return array_map(fn (int $month): string => PartitionManager::partitionName('user_action_log', $first->addMonthsNoOverflow($month)), range(0, 3));
}

/** Every table of the schema named as a partition of the action log, attached or not. */
function actionLogPartitionTables(): array
{
    return array_column(DB::select("select relname from pg_class where relkind = 'r' and relname ~ '^user_action_log_y' order by relname"), 'relname');
}

/** The partition that holds the row. */
function partitionOf(ActionLogEntry $row): string
{
    return DB::selectOne('select tableoid::regclass::text as name from user_action_log where id = ?', [$row->id])->name;
}

afterEach(function (): void {
    if (! isset($this->app)) {
        return;
    }

    foreach (array_diff(actionLogPartitionTables(), migratedPartitions()) as $table) {
        DB::statement("drop table \"{$table}\"");
    }

    app(PartitionManager::class)->ensure('user_action_log', 3);
});

it('has the partitions of the current UTC month and the three after it after migrate, with the partitioned indexes', function (): void {
    $partitions = app(PartitionManager::class)->partitions('user_action_log');

    expect(array_column($partitions, 'name'))->toBe(migratedPartitions())
        ->and($partitions[0]['from']->equalTo(CarbonImmutable::now()->utc()->startOfMonth()))->toBeTrue()
        ->and($partitions[3]['to']->equalTo(CarbonImmutable::now()->utc()->startOfMonth()->addMonthsNoOverflow(4)))->toBeTrue();

    $bounds = DB::selectOne('select pg_get_expr(relpartbound, oid) as bound from pg_class where relname = ?', [$partitions[0]['name']])->bound;
    expect($bounds)->toBe(sprintf(
        "FOR VALUES FROM ('%s+00') TO ('%s+00')",
        $partitions[0]['from']->format('Y-m-d H:i:s'),
        $partitions[0]['to']->format('Y-m-d H:i:s'),
    ));

    foreach ($partitions as $partition) {
        $indexes = DB::select('select indexdef from pg_indexes where tablename = ? order by indexname', [$partition['name']]);

        expect(array_column($indexes, 'indexdef'))->toHaveCount(3)
            ->and(implode("\n", array_column($indexes, 'indexdef')))->toContain('USING brin (created_at) WITH (pages_per_range=\'32\')')
            ->toContain('USING btree (user_id, created_at)')
            ->toContain('USING btree (id, created_at)');
    }

    expect(DB::selectOne("select relkind from pg_class where relname = 'user_action_log'")->relkind)->toBe('p')
        ->and(DB::selectOne("select count(*) as n from pg_inherits i join pg_class c on c.oid = i.inhrelid where i.inhparent = 'user_action_log'::regclass and pg_get_expr(c.relpartbound, c.oid) = 'DEFAULT'")->n)->toBe(0);
});

it('puts the rows of 23:59:59 and 00:00:00 UTC around a month boundary into two partitions', function (): void {
    $boundary = CarbonImmutable::now()->utc()->startOfMonth()->addMonthNoOverflow();
    $before = ActionLogEntry::factory()->at($boundary->subSecond())->create();
    $after = ActionLogEntry::factory()->at($boundary)->create();

    expect(partitionOf($before))->toBe(PartitionManager::partitionName('user_action_log', $boundary->subMonthNoOverflow()))
        ->and(partitionOf($after))->toBe(PartitionManager::partitionName('user_action_log', $boundary))
        ->and($after->id)->toBeGreaterThan($before->id);
});

it('creates nothing on a second ensure', function (): void {
    $manager = app(PartitionManager::class);
    $before = actionLogPartitionTables();

    expect($manager->ensure('user_action_log', 3))->toBe([])
        ->and($manager->ensure('user_action_log', 3))->toBe([])
        ->and(actionLogPartitionTables())->toBe($before)
        ->and(actionLogPartitionTables())->toBe(migratedPartitions());
});

it('creates only the missing months when the window moves on', function (): void {
    $manager = app(PartitionManager::class);
    $next = CarbonImmutable::now()->utc()->startOfMonth()->addMonthNoOverflow();

    expect($manager->ensure('user_action_log', 3, $next))->toBe([PartitionManager::partitionName('user_action_log', $next->addMonthsNoOverflow(3))])
        ->and($manager->ensure('user_action_log', 3, $next))->toBe([]);
});

it('refuses, loudly and without a row, a write whose month has no partition (there is no DEFAULT partition)', function (): void {
    $beyond = CarbonImmutable::now()->utc()->startOfMonth()->addMonthsNoOverflow(4);

    try {
        ActionLogEntry::factory()->at($beyond)->create();
        $this->fail('The insert of a month without a partition was accepted.');
    } catch (QueryException $exception) {
        expect($exception->getCode())->toBe('23514')
            ->and($exception->getMessage())->toContain('no partition of relation "user_action_log" found for row');
    }

    expect(ActionLogEntry::query()->count())->toBe(0);
});

it('drops a partition only once it is wholly older than 180 days, and never the current or a future one', function (): void {
    $manager = app(PartitionManager::class);
    $old = CarbonImmutable::now()->utc()->startOfMonth()->subMonthsNoOverflow(12);
    $upper = $old->addMonthNoOverflow();
    $oldName = PartitionManager::partitionName('user_action_log', $old);
    $nextName = PartitionManager::partitionName('user_action_log', $upper);

    expect($manager->ensure('user_action_log', 1, $old))->toBe([$oldName, $nextName]);
    $oldRow = ActionLogEntry::factory()->at($upper->subSecond())->create();
    $current = ActionLogEntry::factory()->create();

    expect($manager->dropExpired('user_action_log', 180, $upper->addDays(179)))->toBe(['partitions' => [], 'rows' => 0])
        ->and($manager->dropExpired('user_action_log', 180, $upper->addDays(180)))->toBe(['partitions' => [], 'rows' => 0])
        ->and(actionLogPartitionTables())->toContain($oldName);

    expect($manager->dropExpired('user_action_log', 180, $upper->addDays(180)->addSecond()))->toBe(['partitions' => [$oldName], 'rows' => 0])
        ->and(actionLogPartitionTables())->not->toContain($oldName)
        ->toContain($nextName)
        ->and(ActionLogEntry::query()->whereKey($oldRow->id)->exists())->toBeFalse()
        ->and(ActionLogEntry::query()->whereKey($current->id)->exists())->toBeTrue();

    expect($manager->dropExpired('user_action_log', 1))->toBe(['partitions' => [$nextName], 'rows' => 0])
        ->and(actionLogPartitionTables())->toBe(migratedPartitions())
        ->and(ActionLogEntry::query()->whereKey($current->id)->exists())->toBeTrue();
});

it('drops a month of 31 days before its first row is 180 days old, with three daily runs to spare', function (): void {
    $manager = app(PartitionManager::class);
    $month = CarbonImmutable::now()->utc()->startOfYear()->subYear();
    $name = PartitionManager::partitionName('user_action_log', $month);
    $manager->ensure('user_action_log', 0, $month);
    $first = ActionLogEntry::factory()->at($month)->create();

    // The last scheduled run (04:20 in Tashkent) before the row's 180 days are over, and the third run before that one.
    $limit = $month->addDays(180);
    $last = $limit->setTimezone('Asia/Tashkent')->setTime(4, 20);
    $last = $last->lessThan($limit) ? $last : $last->subDay();

    expect($month->daysInMonth)->toBe(31)
        ->and($manager->dropExpired('user_action_log', config('partitions.tables.user_action_log.retention_days'), $last->subDays(3)))->toBe(['partitions' => [$name], 'rows' => 0])
        ->and(ActionLogEntry::query()->whereKey($first->id)->exists())->toBeFalse();
});

it('drops an expired partition that an earlier run marked and detached and did not drop', function (): void {
    $manager = app(PartitionManager::class);
    $old = CarbonImmutable::now()->utc()->startOfMonth()->subMonthsNoOverflow(12);
    $name = PartitionManager::partitionName('user_action_log', $old);
    $manager->ensure('user_action_log', 0, $old);
    DB::statement("comment on table \"{$name}\" is '".PartitionManager::DETACH_MARKER."'");
    DB::statement("alter table user_action_log detach partition \"{$name}\"");

    expect(array_column($manager->partitions('user_action_log'), 'name'))->not->toContain($name)
        ->and($manager->dropExpired('user_action_log', 180))->toBe(['partitions' => [$name], 'rows' => 0])
        ->and(actionLogPartitionTables())->toBe(migratedPartitions());
});

it('leaves alone a detached table of an expired partition name that no detach of its own marked', function (): void {
    $manager = app(PartitionManager::class);
    $old = CarbonImmutable::now()->utc()->startOfMonth()->subMonthsNoOverflow(12);
    $name = PartitionManager::partitionName('user_action_log', $old);
    $manager->ensure('user_action_log', 0, $old);
    DB::statement("alter table user_action_log detach partition \"{$name}\"");

    expect($manager->dropExpired('user_action_log', 180))->toBe(['partitions' => [], 'rows' => 0])
        ->and(actionLogPartitionTables())->toContain($name);
});

it('marks a partition before it detaches it, so a run that dies after the detach leaves a table the next run drops', function (): void {
    $manager = app(PartitionManager::class);
    $old = CarbonImmutable::now()->utc()->startOfMonth()->subMonthsNoOverflow(12);
    $name = PartitionManager::partitionName('user_action_log', $old);
    $manager->ensure('user_action_log', 0, $old);
    $comments = [];
    DB::listen(function ($query) use (&$comments): void {
        if (str_starts_with($query->sql, 'comment on table')) {
            $comments[] = $query->sql;
        }
    });

    $manager->dropExpired('user_action_log', 180);

    expect($comments)->toHaveCount(1)->and($comments[0])->toContain($name);
});

it('reads the bounds of an attached partition from the catalogue, not from its name', function (): void {
    $manager = app(PartitionManager::class);
    $named = CarbonImmutable::now()->utc()->startOfMonth()->subMonthsNoOverflow(12);
    $bound = CarbonImmutable::now()->utc()->startOfMonth()->subMonthsNoOverflow(4);
    $name = PartitionManager::partitionName('user_action_log', $named);
    DB::statement("create table \"{$name}\" (like user_action_log including defaults including constraints)");
    DB::statement(sprintf("alter table user_action_log attach partition \"%s\" for values from ('%s+00') to ('%s+00')", $name, $bound->format('Y-m-d H:i:s'), $bound->addMonthNoOverflow()->format('Y-m-d H:i:s')));

    $partition = collect($manager->partitions('user_action_log'))->firstWhere('name', $name);

    expect($partition['from']->equalTo($bound))->toBeTrue()
        ->and($partition['to']->equalTo($bound->addMonthNoOverflow()))->toBeTrue()
        ->and($manager->dropExpired('user_action_log', 180))->toBe(['partitions' => [], 'rows' => 0])
        ->and(actionLogPartitionTables())->toContain($name);
});

it('leaves lock_timeout as it found it after a drop that timed out behind an open insert', function (): void {
    $manager = app(PartitionManager::class);
    $old = CarbonImmutable::now()->utc()->startOfMonth()->subMonthsNoOverflow(12);
    $manager->ensure('user_action_log', 0, $old);
    config(['database.connections.writer' => config('database.connections.pgsql')]);
    $writer = DB::connection('writer');
    $writer->beginTransaction();
    $writer->insert("insert into user_action_log (user_id, channel, name, props, created_at) values (1, 'app', 'app_launch', '{}', now())");
    DB::statement("set lock_timeout = '7s'");

    try {
        expect(fn () => $manager->dropExpired('user_action_log', 180))->toThrow(QueryException::class);
        expect(DB::selectOne("select current_setting('lock_timeout') as value")->value)->toBe('7s');
    } finally {
        DB::statement('reset lock_timeout');
        $writer->rollBack();
        DB::purge('writer');
    }

    expect($manager->dropExpired('user_action_log', 180)['partitions'])->toBe([PartitionManager::partitionName('user_action_log', $old)]);
});

it('refuses to drop inside a transaction, where DETACH CONCURRENTLY cannot run', function (): void {
    $manager = app(PartitionManager::class);
    $old = CarbonImmutable::now()->utc()->startOfMonth()->subMonthsNoOverflow(12);
    $manager->ensure('user_action_log', 0, $old);

    expect(fn () => DB::transaction(fn () => $manager->dropExpired('user_action_log', 180)))->toThrow(LogicException::class)
        ->and(actionLogPartitionTables())->toContain(PartitionManager::partitionName('user_action_log', $old));
});

it('leaves lock_timeout as it found it after a drop', function (): void {
    $manager = app(PartitionManager::class);
    $manager->ensure('user_action_log', 0, CarbonImmutable::now()->utc()->startOfMonth()->subMonthsNoOverflow(12));
    DB::statement("set lock_timeout = '7s'");

    $manager->dropExpired('user_action_log', 180);

    expect(DB::selectOne("select current_setting('lock_timeout') as value")->value)->toBe('7s');
    DB::statement('reset lock_timeout');
});

it('runs both commands on PostgreSQL', function (): void {
    app(PartitionManager::class)->ensure('user_action_log', 0, CarbonImmutable::now()->utc()->startOfMonth()->subMonthsNoOverflow(12));
    $name = PartitionManager::partitionName('user_action_log', CarbonImmutable::now()->utc()->startOfMonth()->subMonthsNoOverflow(12));

    $this->artisan('partitions:drop-expired')->expectsOutputToContain("user_action_log: dropped {$name}.")->assertSuccessful();
    DB::statement('drop table "'.migratedPartitions()[3].'"');
    $this->artisan('partitions:ensure')->expectsOutputToContain('user_action_log: created '.migratedPartitions()[3].'.')->assertSuccessful();

    expect(actionLogPartitionTables())->toBe(migratedPartitions());
});

it('drops the table with its partitions on rollback and creates them again on migrate', function (): void {
    $migration = require database_path('migrations/2026_11_29_090838_create_user_action_log_table.php');
    app(PartitionManager::class)->ensure('user_action_log', 0, CarbonImmutable::now()->utc()->startOfMonth()->subMonthsNoOverflow(12));

    $migration->down();

    expect(DB::select("select relname from pg_class where relname ~ '^user_action_log'"))->toBe([]);

    DB::transaction(fn () => $migration->up());

    expect(array_column(app(PartitionManager::class)->partitions('user_action_log'), 'name'))->toBe(migratedPartitions())
        ->and(actionLogPartitionTables())->toBe(migratedPartitions());
});

it('finishes with FINALIZE a concurrent detach that timed out behind an open reader, then drops the partition', function (): void {
    $manager = app(PartitionManager::class);
    $old = CarbonImmutable::now()->utc()->startOfMonth()->subMonthsNoOverflow(12);
    $name = PartitionManager::partitionName('user_action_log', $old);
    $manager->ensure('user_action_log', 0, $old);
    config(['database.connections.reader' => config('database.connections.pgsql')]);
    $reader = DB::connection('reader');
    $reader->beginTransaction();
    $reader->select('select count(*) from user_action_log');

    DB::statement("set lock_timeout = '1s'");

    try {
        expect(fn () => DB::statement("alter table user_action_log detach partition \"{$name}\" concurrently"))
            ->toThrow(QueryException::class, 'canceling statement due to lock timeout');
        $current = ActionLogEntry::factory()->create();
    } finally {
        DB::statement('reset lock_timeout');
        $reader->rollBack();
        DB::purge('reader');
    }

    expect(DB::selectOne('select i.inhdetachpending as pending from pg_inherits i join pg_class c on c.oid = i.inhrelid where c.relname = ?', [$name])->pending)->toBeTrue()
        ->and($manager->dropExpired('user_action_log', 180))->toBe(['partitions' => [$name], 'rows' => 0])
        ->and(actionLogPartitionTables())->toBe(migratedPartitions())
        ->and(ActionLogEntry::query()->whereKey($current->id)->exists())->toBeTrue();
});
