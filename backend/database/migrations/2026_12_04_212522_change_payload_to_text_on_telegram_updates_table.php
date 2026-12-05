<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The ledger's payload becomes ciphertext (WP-50, SEC-030, SEC-REQ-036): `text` holding the encrypted JSON of the
     * redacted update (`App\Casts\EncryptedJsonPayload`) instead of the raw `jsonb`. The column is dropped and added
     * again, so the migration first refuses a table with any row: it cannot destroy data. The table is empty in every
     * environment because the webhook stub refused every request before WP-50.
     *
     * SQLite cannot add a NOT NULL column without a default, so the column is added nullable and then made NOT NULL
     * (a table rebuild on SQLite, `SET NOT NULL` on PostgreSQL).
     */
    public function up(): void
    {
        $this->refuseRows();

        Schema::table('telegram_updates', function (Blueprint $table): void {
            $table->dropColumn('payload');
        });

        Schema::table('telegram_updates', function (Blueprint $table): void {
            $table->text('payload')->nullable()->after('chat_id');
        });

        Schema::table('telegram_updates', function (Blueprint $table): void {
            $table->text('payload')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        $this->refuseRows();

        Schema::table('telegram_updates', function (Blueprint $table): void {
            $table->dropColumn('payload');
        });

        Schema::table('telegram_updates', function (Blueprint $table): void {
            $table->jsonb('payload')->nullable()->after('update_id');
        });

        Schema::table('telegram_updates', function (Blueprint $table): void {
            $table->jsonb('payload')->nullable(false)->change();
        });
    }

    /** @throws RuntimeException when `telegram_updates` holds any row */
    private function refuseRows(): void
    {
        if (DB::table('telegram_updates')->exists()) {
            throw new RuntimeException('telegram_updates is not empty: the payload column is replaced only on an empty table. Nothing was changed.');
        }
    }
};
