<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The operator audit (WP-57, G6): one append-only row per state-changing operator command (`delivery:withdraw`,
 * `telegram:broadcast`). No user id. Retention `kept`. Append-only on PostgreSQL: a trigger refuses an update or a
 * delete, as for `owner_moderation_actions`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operator_actions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('action', 32);
            $table->string('subject', 64);
            $table->string('operator', 64);
            $table->string('reason', 255)->nullable();
            $table->timestampTz('created_at');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION operator_actions_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'operator_actions is append-only';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER operator_actions_append_only
                    BEFORE UPDATE OR DELETE ON operator_actions
                    FOR EACH ROW EXECUTE FUNCTION operator_actions_append_only();
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('operator_actions');

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS operator_actions_append_only()');
        }
    }
};
