<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The delivered set (WP-46; task `KV-BE-109`): one row per user and listing that a radar sent or is sending to the
 * user's chat, whatever radar matched it, written only by `App\Services\Delivery\DeliveryLedger`. The unique
 * (`user_id`, `listing_number`) is the claim: whoever inserts the row sends. `first_radar_id` is the radar of the first
 * delivery (not a foreign key: the row outlives the radar); `origin` is `instant`, `digest` or `starter`; `chat_id`
 * and `message_id` are set once the message exists. Rows are kept (numbers only) so a listing is never sent twice,
 * even months later; gone with the user (the erasure registry of WP-47).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('radar_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('listing_number');
            $table->string('source_channel', 64)->nullable();
            $table->unsignedBigInteger('source_post_id')->nullable();
            $table->ulid('first_radar_id')->nullable();
            $table->string('origin', 8);
            $table->bigInteger('chat_id')->nullable();
            $table->bigInteger('message_id')->nullable();
            $table->timestampTz('delivered_at');
            $table->unique(['user_id', 'listing_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('radar_deliveries');
    }
};
