<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The clicks of HOMI's Meta ads (WP-63, DEC-122): one row per recorded `GET /go/{code}`, kept seven days
 * (`AdClick::prunable()`, hourly). `token` is the click part of the bot's payload, `event_key` the base of the events'
 * `event_id`; `ip` is `inet` on PostgreSQL. `user_id` is set when the click's link starts the bot, so the row goes
 * with the user (the erasure registry of WP-47; the cascade is the last guard). `start_sent_at` and `radar_sent_at`
 * are the moments the two events were queued.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_clicks', function (Blueprint $table): void {
            $table->id();
            $table->char('token', 16)->unique();
            $table->char('event_key', 16);
            $table->string('campaign', 32);
            $table->string('fbclid', 500);
            $table->ipAddress('ip');
            $table->string('user_agent', 512);
            $table->timestampTz('clicked_at')->index();
            $table->foreignId('user_id')->nullable()->index()->constrained()->cascadeOnDelete();
            $table->timestampTz('start_sent_at')->nullable();
            $table->timestampTz('radar_sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_clicks');
    }
};
