<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The bot-only setting "service news" (WP-56, BR-BOT-080): whether the user wants the service's news broadcasts
 * (WP-57). Default `true`, the value seen on the legacy test account (BR-BOT-075). Neither shown nor accepted by
 * `GET|PATCH /api/v1/settings`: the Mini App contract is unchanged. Additive; existing rows get the default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_settings', function (Blueprint $table): void {
            $table->boolean('service_news')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('user_settings', function (Blueprint $table): void {
            $table->dropColumn('service_news');
        });
    }
};
