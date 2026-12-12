<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The call log of the language-model gateway (WP-55, SEC-REQ-044): one row per call that reached a provider — its task
 * and prompt version, the provider and model the configuration named, the SHA-256 of the masked input, the tokens, the
 * cost in micro-USD and the outcome. No text column of any kind and no user link (rule 7, SEC-REQ-047): the message,
 * its masked form, the transcript and the answer are never stored. `privacy:purge-operational` deletes a row after 180
 * days along the index on `created_at` (config/retention.php); the erasure registry lists the table as exempt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('llm_calls', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('task', 32);
            $table->string('prompt_version', 16);
            $table->string('provider', 64);
            $table->string('model', 64);
            $table->char('masked_input_sha256', 64);
            $table->integer('input_tokens');
            $table->integer('output_tokens');
            $table->bigInteger('cost_micro_usd');
            $table->string('status', 16);
            $table->string('error_code', 32)->nullable();
            $table->timestampTz('created_at');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('llm_calls');
    }
};
