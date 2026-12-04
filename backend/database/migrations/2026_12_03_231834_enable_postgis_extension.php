<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PostGIS for the owner listings' points and HOMI's own boundaries (WP-84, DEC-79). On the servers the production
 * track installs the extension before the deploy (it needs a superuser), so `IF NOT EXISTS` is a no-op there; without
 * it this migration fails and nothing after it runs. SQLite (the default test suite and the local end-to-end run)
 * stores the points as text and has no PostGIS function: every PostGIS query runs behind `PlaceLookup`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE EXTENSION IF NOT EXISTS postgis');
        }
    }

    /** The extension stays: other schemas of the database may use it, and dropping it needs a superuser. */
    public function down(): void {}
};
