<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The deny list behind `reject_reason: denied` (WP-84 part B): author keys only, never a number. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_phone_denials', function (Blueprint $table): void {
            $table->string('phone_author_key', 96)->primary();
            $table->string('reason', 64);
            $table->string('added_by', 64);
            $table->timestampTz('created_at');
            $table->timestampTz('last_hit_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_phone_denials');
    }
};
