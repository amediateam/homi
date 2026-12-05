<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where a user came to the bot from (WP-52, BR-BOT-096, BR-BOT-098): one row per `/start` that carries a storable
 * payload — its kind and raw value, the parsed source, tag, SEO language and slice, the landing's visit id, and the
 * listing of a hand-off with its source channel and post once the hand-off resolved it. The first row is the first
 * touch, the latest the last; at most `bot.attribution.max_rows` rows per user, the newest overwritten beyond it.
 * (`user_id`, `touched_at`) serves both touches, (`visit_id`) the join of WP-47. Gone with the user (the erasure
 * registry of WP-47; the cascade is the last guard).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_attributions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('raw_payload', 64);
            $table->string('source', 40)->nullable();
            $table->string('tag', 40)->nullable();
            $table->string('seo_lang', 2)->nullable();
            $table->string('seo_slice', 64)->nullable();
            $table->char('visit_id', 10)->nullable()->index();
            $table->unsignedBigInteger('listing_number')->nullable();
            $table->string('source_channel', 64)->nullable();
            $table->unsignedBigInteger('source_post_id')->nullable();
            $table->timestampTz('touched_at');
            $table->index(['user_id', 'touched_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_attributions');
    }
};
