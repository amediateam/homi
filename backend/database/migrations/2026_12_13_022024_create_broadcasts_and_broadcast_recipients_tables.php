<?php

use App\Enums\Delivery\BroadcastRecipientStatus;
use App\Enums\Delivery\BroadcastStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('broadcasts', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('audience', 32);
            $table->json('texts');
            $table->string('created_by', 64);
            $table->unsignedBigInteger('dry_run_count')->nullable();
            $table->char('confirm_token_hash', 64)->nullable();
            $table->timestampTz('confirm_token_expires_at')->nullable();
            $table->timestampTz('confirmed_at')->nullable();
            $table->string('status', 16)->default(BroadcastStatus::Draft->value);
            $table->unsignedInteger('dispatch_generation')->default(0);
            $table->unsignedBigInteger('dispatch_cursor')->default(0);
            $table->timestampsTz();
        });

        Schema::create('broadcast_recipients', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('broadcast_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 16)->default(BroadcastRecipientStatus::Pending->value);
            $table->bigInteger('message_id')->nullable();
            $table->timestampTz('attempted_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['broadcast_id', 'user_id']);
            $table->index(['broadcast_id', 'status', 'id']);
            $table->index('user_id');
            $table->index(['created_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broadcast_recipients');
        Schema::dropIfExists('broadcasts');
    }
};
