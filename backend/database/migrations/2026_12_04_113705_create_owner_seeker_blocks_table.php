<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An owner closed his flats to a seeker (WP-85, DEC-85): the seeker turned out a realtor (`agent`) or late (`late`).
 * His later requests on that owner's listings answer `409 request_closed`. Kept while both users exist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_seeker_blocks', function (Blueprint $table): void {
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('seeker_id')->constrained('users')->cascadeOnDelete();
            $table->string('reason', 16);
            $table->timestampTz('created_at');

            $table->primary(['owner_id', 'seeker_id']);
            $table->index(['seeker_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_seeker_blocks');
    }
};
