<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The delivered-card log of the bot (WP-53, BR-DATA-016, `04` §5): one row per listing card the bot sent, with the
 * chat and message that hold it, so a withdrawn listing can be edited in every chat that shows it (WP-57). Ids only,
 * never text (BR-BOT-085). `message_id` is null only for a `failed` send. The unique key lets one digest message hold
 * several listings; (`listing_number`, `state`) serves the fan-out of withdrawn edits, (`user_id`, `sent_at`) erasure
 * and support, (`radar_id`) the radar's copies. Not partitioned (WP-53, "The delivered-card log"). `radar:prune` nulls
 * `chat_id` and `message_id` after `delivery.outbox_retention_days`, as for `radar_deliveries`, and deletes `failed`
 * rows after three days (security review F5); the erasure removes a user's rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bot_listing_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('chat_id')->nullable();
            $table->bigInteger('message_id')->nullable();
            $table->unsignedBigInteger('listing_number');
            $table->string('source_channel', 64)->nullable();
            $table->unsignedBigInteger('source_post_id')->nullable();
            $table->foreignUlid('radar_id')->nullable()->constrained()->nullOnDelete();
            $table->string('origin', 16);
            $table->boolean('is_photo');
            $table->string('state', 24)->default('sent');
            $table->timestampTz('sent_at');
            $table->timestampTz('edited_at')->nullable();
            $table->unique(['chat_id', 'message_id', 'listing_number']);
            $table->index(['listing_number', 'state']);
            $table->index(['user_id', 'sent_at']);
            $table->index('radar_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bot_listing_messages');
    }
};
