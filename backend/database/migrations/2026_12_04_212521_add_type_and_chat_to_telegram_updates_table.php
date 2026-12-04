<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The update ledger's type, chat and sender (WP-50, additive): `update_type` is the first key of the update other
     * than `update_id`; `chat_id` is the chat of a message, a callback's message or a membership change, in clear text
     * because the job orders the updates of one chat by it; `from_user_id` is the Telegram id of the user the update
     * comes from (`from.id` of its object), so the erasure also finds the user's group messages and inline callbacks,
     * whose chat is not theirs or is missing. Both are personal data (in a private chat `chat_id` is the user's id),
     * covered by the retention and the erasure, never a log field. The erasure looks rows up by either column alone.
     */
    public function up(): void
    {
        Schema::table('telegram_updates', function (Blueprint $table): void {
            $table->string('update_type', 32)->nullable()->after('update_id');
            $table->bigInteger('chat_id')->nullable()->after('update_type');
            $table->bigInteger('from_user_id')->nullable()->after('chat_id');

            $table->index(['bot_id', 'chat_id', 'update_id']);
            $table->index('chat_id');
            $table->index('from_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_updates', function (Blueprint $table): void {
            $table->dropIndex(['from_user_id']);
            $table->dropIndex(['chat_id']);
            $table->dropIndex(['bot_id', 'chat_id', 'update_id']);
            $table->dropColumn(['update_type', 'chat_id', 'from_user_id']);
        });
    }
};
