<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The per-chat command menu the bot set for a user's chat (WP-52, `BotCommandList`): its locale and the version of the
 * command list. Both null = the chat shows the default scopes. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('bot_commands_locale', 2)->nullable();
            $table->string('bot_commands_version', 8)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['bot_commands_locale', 'bot_commands_version']);
        });
    }
};
