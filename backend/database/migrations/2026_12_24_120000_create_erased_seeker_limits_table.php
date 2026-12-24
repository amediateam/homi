<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What still limits a seeker after his erasure (WP-85, by the precedent of DEC-117 and DEC-125): the number of requests
 * he sent that Asia/Tashkent day (`requests`, a row without an owner) and the owners who closed their flats to him (a
 * row per `owner_id`). Keyed by the subject hash of the erasure ledger, never by a Telegram id or his user id; `key_id`
 * names the `ERASURE_SUBJECT_KEY` that made the hash, as in the ledger, so a changed key is noticed. No row
 * counts past its `expires_at`, and `privacy:purge-operational` deletes it then. An owner's erasure takes his rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('erased_seeker_limits', function (Blueprint $table): void {
            $table->id();
            $table->char('subject_hash', 64);
            $table->char('key_id', 16);
            $table->foreignId('owner_id')->nullable()->index()->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('requests')->nullable();
            $table->timestampTz('expires_at')->index();
            $table->timestampTz('created_at');

            $table->unique(['subject_hash', 'owner_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('erased_seeker_limits');
    }
};
