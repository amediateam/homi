<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The audit of the cabinet's moderation (WP-84 part B, SEC-REQ-046): hold, release, withdraw and deny_phone with who
 * did it. No user link and no foreign key, so it outlives the listing. Append-only on PostgreSQL: a trigger refuses
 * `UPDATE` and `DELETE`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_moderation_actions', function (Blueprint $table): void {
            $table->id();
            $table->char('owner_listing_id', 26)->nullable()->index();
            $table->string('action', 16);
            $table->string('reason', 255);
            $table->string('by', 64);
            $table->string('system_user', 64);
            $table->timestampTz('created_at');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION owner_moderation_actions_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'owner_moderation_actions is append-only';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER owner_moderation_actions_append_only
                    BEFORE UPDATE OR DELETE ON owner_moderation_actions
                    FOR EACH ROW EXECUTE FUNCTION owner_moderation_actions_append_only();
                SQL);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_moderation_actions');

        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS owner_moderation_actions_append_only()');
        }
    }
};
