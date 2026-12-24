<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether the logged copy is a rich message (WP-66): neither a photo with a caption nor a text, so its edits go through
 * `editMessageText` with a `rich_message`. The constant default rewrites no row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bot_listing_messages', function (Blueprint $table): void {
            $table->boolean('is_rich')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('bot_listing_messages', function (Blueprint $table): void {
            $table->dropColumn('is_rich');
        });
    }
};
