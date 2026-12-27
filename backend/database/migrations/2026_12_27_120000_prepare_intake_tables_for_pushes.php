<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The intake opens (WP-102). `intake_events.payload` holds the authors' phone numbers, so it becomes ciphertext
     * (`encrypted:array`, `text`) instead of `jsonb`; `intake_requests.request_hash` tells a replay from another body
     * sent under the same key. Both tables are empty in every environment, because no route wrote to them before; the
     * migration refuses a table with rows, so it cannot destroy data.
     *
     * SQLite cannot add a NOT NULL column without a default, so the payload is added nullable and then made NOT NULL.
     */
    public function up(): void
    {
        $this->refuseRows();

        Schema::table('intake_events', function (Blueprint $table): void {
            $table->dropColumn('payload');
        });
        Schema::table('intake_events', function (Blueprint $table): void {
            $table->text('payload')->nullable();
        });
        Schema::table('intake_events', function (Blueprint $table): void {
            $table->text('payload')->nullable(false)->change();
        });
        Schema::table('intake_requests', function (Blueprint $table): void {
            $table->char('request_hash', 64)->default('');
        });

        // The ages `privacy:purge-operational` reads (config/retention.php).
        Schema::table('intake_events', fn (Blueprint $table) => $table->index('received_at'));
        Schema::table('intake_requests', fn (Blueprint $table) => $table->index('created_at'));
    }

    public function down(): void
    {
        $this->refuseRows();

        Schema::table('intake_requests', function (Blueprint $table): void {
            $table->dropIndex(['created_at']);
            $table->dropColumn('request_hash');
        });
        Schema::table('intake_events', function (Blueprint $table): void {
            $table->dropIndex(['received_at']);
            $table->dropColumn('payload');
        });
        Schema::table('intake_events', function (Blueprint $table): void {
            $table->jsonb('payload')->nullable();
        });
        Schema::table('intake_events', function (Blueprint $table): void {
            $table->jsonb('payload')->nullable(false)->change();
        });
    }

    /** @throws RuntimeException when an intake table holds any row */
    private function refuseRows(): void
    {
        foreach (['intake_events', 'intake_requests'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException("{$table} is not empty: its columns are replaced only on an empty table. Nothing was changed.");
            }
        }
    }
};
