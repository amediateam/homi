<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two columns of the erasure ledger `erasure_requests` (WP-47, review fix round 1):
 *
 * - `key_id`: the id of the `ERASURE_SUBJECT_KEY` that made the row's `subject_hash` (`SubjectKey::keyId()`: the first
 *   16 hex digits of an HMAC of a constant under the key). Every writer sets it; a row of another key id means the key
 *   changed, which `UserResolver` reports as a critical line because DEC-116 can no longer find that subject. Null only
 *   on a row written before this migration (there are none: the table is new in the same package). Indexed for that
 *   check (`where key_id <> ?`).
 * - `posthog_first_pass_at`: when PostHog took the first person deletion; the ids stay (encrypted) until the second
 *   deletion 24 hours later (status `second_pass_due`, `RequestPostHogPersonDeletion`).
 *
 * The table is new and small, so adding nullable columns and an index locks nothing for long.
 *
 * Rollback: drops the two columns and the index; the second deletion then has no time to wait for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('erasure_requests', function (Blueprint $table): void {
            $table->char('key_id', 16)->nullable()->index();
            $table->timestampTz('posthog_first_pass_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('erasure_requests', function (Blueprint $table): void {
            $table->dropIndex(['key_id']);
            $table->dropColumn(['key_id', 'posthog_first_pass_at']);
        });
    }
};
