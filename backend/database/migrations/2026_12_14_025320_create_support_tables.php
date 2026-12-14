<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Support bot tables (WP-59): threads, per-operator relay pointers and staff reachability. On PostgreSQL, CHECK
 * constraints enforce the `status` and `chat_state` enum domains and require `blocked_at` whenever `status = 'blocked'`
 * (Y12).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_threads', function (Blueprint $table): void {
            $table->id();
            $table->bigInteger('telegram_chat_id')->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->index('user_id');
            $table->string('locale', 5)->nullable();
            $table->unsignedBigInteger('listing_number')->nullable();
            $table->string('status', 16);
            $table->string('chat_state', 16)->nullable();
            $table->timestampTz('blocked_at')->nullable();
            $table->timestampTz('last_user_message_at')->nullable();
            $table->timestampTz('last_operator_message_at')->nullable();
            $table->timestampsTz();
            $table->index(['status', 'last_user_message_at', 'last_operator_message_at']);
            $table->index(['status', 'blocked_at']);
        });

        Schema::create('support_relays', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('thread_id')->constrained('support_threads')->cascadeOnDelete();
            $table->bigInteger('operator_chat_id');
            $table->unsignedBigInteger('operator_message_id');
            $table->unsignedBigInteger('source_update_id')->nullable();
            $table->string('purpose', 16)->nullable();
            $table->timestampTz('created_at')->index();
            $table->unique(['operator_chat_id', 'operator_message_id']);
            $table->unique(['thread_id', 'source_update_id', 'operator_chat_id', 'purpose'], 'support_relays_update_unique');
            $table->index(['thread_id', 'operator_chat_id', 'created_at'], 'support_relays_header_index');
        });

        Schema::create('support_operators', function (Blueprint $table): void {
            $table->bigInteger('telegram_user_id')->primary();
            $table->string('chat_state', 16);
            $table->timestampTz('last_seen_at')->nullable();
            $table->timestampsTz();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE support_threads ADD CONSTRAINT support_threads_status_check CHECK (status IN ('open', 'closed', 'blocked'))");
            DB::statement("ALTER TABLE support_threads ADD CONSTRAINT support_threads_chat_state_check CHECK (chat_state IS NULL OR chat_state IN ('unknown', 'active', 'blocked'))");
            DB::statement("ALTER TABLE support_threads ADD CONSTRAINT support_threads_blocked_at_check CHECK (status <> 'blocked' OR blocked_at IS NOT NULL)");
            DB::statement("ALTER TABLE support_operators ADD CONSTRAINT support_operators_chat_state_check CHECK (chat_state IN ('unknown', 'active', 'blocked'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('support_relays');
        Schema::dropIfExists('support_threads');
        Schema::dropIfExists('support_operators');
    }
};
