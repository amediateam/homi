<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The update ledger's type and chat (WP-50, additive): `update_type` is the first key of the update other than
     * `update_id`; `chat_id` is the chat of a message, a callback's message or a membership change, in clear text
     * because the job orders the updates of one chat by it and the erasure deletes a user's rows by it. In a private
     * chat it equals the Telegram user id: personal data, covered by the retention and the erasure, never a log field.
     */
    public function up(): void
    {
        Schema::table('telegram_updates', function (Blueprint $table): void {
            $table->string('update_type', 32)->nullable()->after('update_id');
            $table->bigInteger('chat_id')->nullable()->after('update_type');

            $table->index(['bot_id', 'chat_id', 'update_id']);
        });
    }

    public function down(): void
    {
        Schema::table('telegram_updates', function (Blueprint $table): void {
            $table->dropIndex(['bot_id', 'chat_id', 'update_id']);
            $table->dropColumn(['update_type', 'chat_id']);
        });
    }
};
