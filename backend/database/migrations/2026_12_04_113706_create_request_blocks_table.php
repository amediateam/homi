<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The global block of a seeker's contact requests (WP-85, BR-API-185): set and lifted by an operator
 * (`requests:block`, `requests:unblock`), who is named with the system user he ran the command as. A blocked seeker's
 * requests answer `403 requests_blocked`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('request_blocks', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->string('reason', 64);
            $table->string('by', 64);
            $table->string('system_user', 64);
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('request_blocks');
    }
};
