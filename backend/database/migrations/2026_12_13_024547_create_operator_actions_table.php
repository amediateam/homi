<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The operator audit (WP-57, G6): one append-only row per state-changing operator command (`delivery:withdraw`,
 * `telegram:broadcast`). No user id. Retention `kept`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operator_actions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('action', 32);
            $table->string('subject', 64);
            $table->string('operator', 64);
            $table->string('reason', 255)->nullable();
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operator_actions');
    }
};
