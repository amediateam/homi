<?php

use App\Services\Analytics\PartitionManager;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The action log (WP-47): what a user pressed and when, from the Mini App or the bot, never what they typed. One row
 * per event, written only by `App\Services\Analytics\ActionLogger` (stage A2); `user_id` has no foreign key (a
 * foreign key to a partitioned log would make every user delete scan it) and is erased by the erasure registry;
 * `created_at` is the server's receipt time in UTC.
 *
 * On PostgreSQL the table is partitioned by `RANGE (created_at)` into UTC months (`user_action_log_y2026m11`) and the
 * migration creates the current month and `partitions.tables.user_action_log.months_ahead` (3) after it through
 * `PartitionManager::ensure()`; there is no DEFAULT partition (a row of a month without a partition fails its insert,
 * see `PartitionManager`). The primary key holds the partition key, as PostgreSQL requires; the identity is the
 * parent's, shared by every partition. Retention is by partition: `partitions:drop-expired` drops a month before
 * its oldest row is 180 days old (`config/partitions.php`), never a row-level delete.
 *
 * The indexes are partitioned indexes on the parent, so every partition attached later gets them, built on the new
 * empty table by the attach. A partitioned parent cannot take `CREATE INDEX CONCURRENTLY`, and none is needed: the
 * table is new and empty, so the migration keeps the default transaction and locks nothing that exists.
 *
 * - BRIN on `created_at` (`pages_per_range = 32`, rows arrive in time order): the reads by time inside a month that
 *   partition pruning leaves, `select name, count(*) from user_action_log where created_at >= ? and created_at < ?
 *   group by name` (the event counts of a period);
 * - btree (`user_id`, `created_at`): one user's rows, `delete from user_action_log where user_id = ?` (erasure, and
 *   its second pass over the rows written after it with `and created_at >= ?`).
 *
 * On SQLite (the tests) it is a plain table with the same columns and indexes (a btree on `created_at` for the BRIN);
 * `partitions:drop-expired` deletes its rows by age instead.
 *
 * Rollback: `drop table if exists user_action_log` (its partitions go with it).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            Schema::create('user_action_log', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('channel', 8);
                $table->string('name', 40);
                $table->json('props')->default('{}');
                $table->char('error_fingerprint', 16)->nullable();
                $table->timestampTz('created_at');
                $table->index(['user_id', 'created_at']);
                $table->index('created_at');
            });

            return;
        }

        DB::statement(<<<'SQL'
            create table user_action_log (
                id bigint generated always as identity,
                user_id bigint not null,
                channel varchar(8) not null,
                name varchar(40) not null,
                props jsonb not null default '{}',
                error_fingerprint char(16) null,
                created_at timestamptz not null,
                primary key (id, created_at)
            ) partition by range (created_at)
            SQL);
        DB::statement('create index user_action_log_created_at_brin on user_action_log using brin (created_at) with (pages_per_range = 32)');
        DB::statement('create index user_action_log_user_id_created_at_index on user_action_log (user_id, created_at)');

        app(PartitionManager::class)->ensure('user_action_log', Config::integer('partitions.tables.user_action_log.months_ahead'));
    }

    public function down(): void
    {
        Schema::dropIfExists('user_action_log');
    }
};
