<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The erasure ledger (WP-47): one row per erased subject, written by `App\Services\Privacy\ErasureService` in the
 * transaction that deletes the user. It never holds a Telegram id or a user id:
 *
 * - `subject_hash`: HMAC-SHA-256 of the Telegram id with `ERASURE_SUBJECT_KEY` (64 hex), unique, so a second erasure of
 *   the same subject updates its row;
 * - `source`: `bot`, `operator`, `api` or `replay`; `requested_at` and `db_erased_at`: when the erasure was asked for
 *   and when its transaction ran;
 * - `blocked_at` (DEC-116): set when the subject was blocked at the access gate at this erasure, null otherwise;
 *   `App\Services\Identity\UserResolver` gives the same Telegram user signing in again a blocked grant while it is
 *   set;
 * - `posthog_status`: `pending`, `done`, `skipped_not_configured` or `posthog_failed`; `posthog_pending`: the analytics
 *   distinct ids PostHog has not confirmed deleting yet, encrypted with the application key (a random UUID per user,
 *   never a Telegram id), null once done; `posthog_done_at`.
 *
 * Indexes: the unique `subject_hash` serves `UserResolver`'s lookup on a first contact (`where subject_hash = ?`) and
 * the erasure's own upsert; `posthog_status` serves `privacy:retry-posthog` (`where posthog_status in (…)`). The table
 * is new, so nothing is locked.
 *
 * Rollback: `drop table if exists erasure_requests`, which loses the ledger: run it only where no erasure was made.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erasure_requests', function (Blueprint $table): void {
            $table->id();
            $table->char('subject_hash', 64)->unique();
            $table->string('source', 16);
            $table->timestampTz('requested_at');
            $table->timestampTz('db_erased_at');
            $table->timestampTz('blocked_at')->nullable();
            $table->string('posthog_status', 32)->index();
            $table->text('posthog_pending')->nullable();
            $table->timestampTz('posthog_done_at')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erasure_requests');
    }
};
