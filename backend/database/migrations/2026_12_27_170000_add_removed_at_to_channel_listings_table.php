<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_listings', function (Blueprint $table): void {
            $table->timestampTz('removed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('channel_listings', function (Blueprint $table): void {
            $table->dropColumn('removed_at');
        });
    }
};
