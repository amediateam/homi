<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The evidence of every automatic hold (WP-84 part B): counts only, never a key, a number or a user id. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_check_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('owner_listing_id')->constrained()->cascadeOnDelete();
            $table->string('signal', 16);
            $table->json('counts');
            $table->string('rule_version', 16);
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_check_results');
    }
};
