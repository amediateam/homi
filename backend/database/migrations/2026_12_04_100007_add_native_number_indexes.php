<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Partial indexes on the native listing numbers (WP-84 part B, `OwnerStats`): the owner's stats count `listing_views`,
 * `favorites` and `radar_deliveries` by a native number, which no index of those tables leads with. Only native rows
 * (`listing_number >= 10000000`, `owner.native_number_floor`) are indexed, so the indexes stay small; the counts
 * repeat the predicate as a literal. PostgreSQL only: the SQLite test tables are tiny.
 */
return new class extends Migration
{
    private const array TABLES = ['listing_views', 'favorites', 'radar_deliveries'];

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::TABLES as $table) {
            DB::statement("CREATE INDEX IF NOT EXISTS {$table}_native_number_index ON {$table} (listing_number) WHERE listing_number >= 10000000");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::TABLES as $table) {
            DB::statement("DROP INDEX IF EXISTS {$table}_native_number_index");
        }
    }
};
