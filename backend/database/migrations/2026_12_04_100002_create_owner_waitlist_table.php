<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The users who asked to be told when the cabinet opens (WP-84 part B, BR-API-182). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_waitlist', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_waitlist');
    }
};
