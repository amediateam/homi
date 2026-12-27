<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $concurrently = DB::getDriverName() === 'pgsql' ? 'CONCURRENTLY' : '';
        DB::statement("CREATE INDEX {$concurrently} IF NOT EXISTS channel_group_index ON channel_listings (duplicate_group) WHERE duplicate_group IS NOT NULL");
        DB::statement("CREATE INDEX {$concurrently} IF NOT EXISTS channel_photo_key_index ON channel_listing_photos (source_key, channel_listing_id)");

        Schema::create('channel_listing_merges', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('listing_id')->constrained('channel_listings')->cascadeOnDelete();
            $table->foreignUlid('main_listing_id')->constrained('channel_listings')->cascadeOnDelete();
            $table->string('rule', 24);
            $table->integer('matcher_version');
            $table->json('facts');
            $table->timestampTz('merged_at');
            $table->timestampTz('reverted_at')->nullable();
            $table->string('reverted_by', 24)->nullable();
            $table->index(['listing_id', 'main_listing_id', 'reverted_by']);
            $table->index('main_listing_id');
        });
        DB::statement('CREATE UNIQUE INDEX channel_merge_open ON channel_listing_merges (listing_id) WHERE reverted_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_listing_merges');
        $concurrently = DB::getDriverName() === 'pgsql' ? 'CONCURRENTLY' : '';
        DB::statement("DROP INDEX {$concurrently} IF EXISTS channel_photo_key_index");
        DB::statement("DROP INDEX {$concurrently} IF EXISTS channel_group_index");
    }
};
