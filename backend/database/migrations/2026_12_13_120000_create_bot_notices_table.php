<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_notices', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('kind', 32);
            $table->char('subject', 26);
            $table->string('occasion', 16)->default('');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 16);
            $table->string('fail_reason', 32)->nullable();
            $table->bigInteger('chat_id')->nullable();
            $table->bigInteger('message_id')->nullable();
            $table->timestampTz('claimed_at')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->string('redaction_cause', 16)->nullable();
            $table->timestampTz('redaction_started_at')->nullable();
            $table->timestampTz('redacted_at')->nullable();
            $table->timestampsTz();

            $table->unique(['kind', 'subject', 'occasion', 'user_id']);
            $table->index('created_at');
            $table->index('user_id');
            $table->index(['status', 'redaction_started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_notices');
    }
};
