<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the bot sent the user the first-radar tip (WP-54, BOT-053, BR-BOT-050): set by `SendStarterList` as it sends the
 * tip, so the tip goes once per user — also after every radar was deleted. Null = never sent. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestampTz('first_radar_tip_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('first_radar_tip_sent_at');
        });
    }
};
