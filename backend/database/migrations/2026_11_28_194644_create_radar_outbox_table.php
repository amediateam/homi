<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The radar outbox (WP-46): what a radar matched for a user and when it may leave, written by
 * `App\Services\Delivery\DeliveryPlanner` and worked off by `App\Services\Delivery\DatabaseRadarOutbox` for the bot's
 * sender (WP-57). One row per user and listing (unique), whatever radar matched it. `kind` is `instant`, `quiet_hold`
 * (an instant match held over quiet hours) or `digest`; `release_at` is when it may leave, in UTC (ADR-0006), and the
 * held and digest rows of one user that share it leave as one message. `claimed_at` marks a claim, `sending_at` the
 * moment the delivery job handed the claimed row to the sender (a stale claim with it set has an unknown outcome and is
 * never sent again: at most once, DEC-114), `sent_at` and `failed_at` (with `fail_reason`) the end; `attempts` counts
 * failed sends, `author_checks` the card reads of its author check refused for a reason of the card's own (the tenth
 * fails it as `author_unchecked`; contention and outages never count). `radar_id` is a
 * ULID, not a foreign key: the row is dropped by a listener when its radar goes (stage B), which the index serves.
 * (`sent_at`, `failed_at`, `release_at`) serves the due rows, (`user_id`, `release_at`) the rows of one user. Gone
 * with the user (the erasure registry of WP-47).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('radar_outbox', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->ulid('radar_id')->nullable()->index();
            $table->unsignedBigInteger('listing_number');
            $table->string('source_channel', 64)->nullable();
            $table->unsignedBigInteger('source_post_id')->nullable();
            $table->string('kind', 16);
            $table->timestampTz('matched_at');
            $table->timestampTz('release_at');
            $table->timestampTz('claimed_at')->nullable();
            $table->timestampTz('sending_at')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('failed_at')->nullable();
            $table->string('fail_reason', 32)->nullable();
            $table->smallInteger('attempts')->default(0);
            $table->smallInteger('author_checks')->default(0);
            $table->unique(['user_id', 'listing_number']);
            $table->index(['sent_at', 'failed_at', 'release_at']);
            $table->index(['user_id', 'release_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('radar_outbox');
    }
};
