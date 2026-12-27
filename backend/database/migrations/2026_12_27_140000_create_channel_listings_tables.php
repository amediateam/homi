<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The listings of Telegram channels (WP-103, ADR-0009), written from the events of the intake and read by the `native`
 * driver beside the owner listings. A listing gets its number when it first appears (the sequence
 * `channel_listing_numbers` from `intake.number_start`), below `owner.native_number_floor`: such a number is a sourced
 * listing everywhere in HOMI (`ListingNumber::isNative()` is false), so reports, blocked authors, favourites and radars
 * work on it as they are. `text` and `phone` are ciphertext, because both hold the author's number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('source_channels', function (Blueprint $table): void {
            $table->id();
            $table->bigInteger('tg_id')->unique();
            $table->string('username', 32)->nullable()->index();
            $table->string('title', 255)->nullable();
            // The city of a post that names none.
            $table->string('city', 64)->nullable();
            // Set when the channel's admin asked to be left out: nothing of it is shown or taken again.
            $table->timestampTz('opted_out_at')->nullable();
            $table->timestampsTz();
        });

        Schema::create('channel_listings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->unsignedBigInteger('number')->unique();
            $table->foreignUlid('source_listing_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('source_channel_id')->constrained();
            $table->unsignedBigInteger('post_id');
            $table->smallInteger('segment_index')->default(0);
            $table->string('post_url', 255)->nullable();
            $table->unsignedBigInteger('source_version');
            $table->string('status', 16)->default('active');
            // The listing this one repeats (WP-104); a listing with it is in no list, its number answers the other one.
            $table->ulid('merged_into_id')->nullable()->index();
            $table->string('duplicate_group', 64)->nullable();

            $table->string('deal', 16);
            $table->string('type', 16);
            $table->string('city', 64);
            $table->string('district_code', 64)->nullable();
            $table->string('landmark', 255)->nullable();
            $table->geography('location', subtype: 'point', srid: 4326)->nullable();
            $table->smallInteger('rooms')->nullable();
            $table->smallInteger('floor')->nullable();
            $table->smallInteger('floors_total')->nullable();
            $table->decimal('area_m2', 9, 1)->nullable();
            $table->decimal('land_sotka', 9, 2)->nullable();
            $table->bigInteger('price')->nullable();
            $table->char('currency', 3)->nullable();
            $table->integer('price_usd')->nullable();
            $table->boolean('negotiable')->default(false);
            $table->string('renovation', 32)->nullable();
            $table->boolean('furniture')->nullable();
            $table->boolean('pets')->nullable();
            $table->json('price_history');

            $table->text('text')->nullable();
            $table->string('language', 16)->nullable();
            $table->text('phone')->nullable();
            $table->string('contact_username', 32)->nullable();
            $table->string('author_key', 96)->nullable()->index();
            $table->string('author_role', 8)->default('unknown');
            $table->boolean('has_video')->default(false);

            $table->timestampTz('posted_at');
            $table->timestampTz('left_feed_at')->nullable();
            $table->timestampTz('purged_at')->nullable();
            $table->timestampsTz();

            $table->index(['source_channel_id', 'post_id']);
        });

        // The feed: the default order, and the two orders by price.
        DB::statement("CREATE INDEX channel_listings_feed_index ON channel_listings (city, deal, posted_at DESC, number DESC) WHERE status = 'active' AND merged_into_id IS NULL");
        DB::statement("CREATE INDEX channel_listings_price_index ON channel_listings (city, deal, price_usd, number DESC) WHERE status = 'active' AND merged_into_id IS NULL");
        // `intake:purge` reads the listings that left the feed.
        DB::statement('CREATE INDEX channel_listings_purge_index ON channel_listings (left_feed_at) WHERE purged_at IS NULL');

        Schema::create('channel_listing_photos', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('channel_listing_id')->constrained()->cascadeOnDelete();
            $table->smallInteger('position');
            // The photo's SHA-256 as the collector sent it, else the SHA-256 of its address: a photo keeps its row.
            $table->char('source_key', 64);
            $table->text('source_url');
            $table->string('status', 16)->default('pending');
            $table->string('path', 255)->nullable();
            // The picture's 64-bit difference hash, for finding the same photo encoded anew (WP-104).
            $table->char('fingerprint', 16)->nullable()->index();
            $table->timestampTz('fetched_at')->nullable();
            $table->timestampsTz();

            $table->unique(['channel_listing_id', 'source_key']);
            $table->index(['status', 'created_at']);
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX channel_listings_location_gist ON channel_listings USING gist (location)');

            $start = Config::integer('intake.number_start');
            DB::statement("CREATE SEQUENCE IF NOT EXISTS channel_listing_numbers AS bigint START WITH {$start} MINVALUE {$start}");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('channel_listing_photos');
        Schema::dropIfExists('channel_listings');
        Schema::dropIfExists('source_channels');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP SEQUENCE IF EXISTS channel_listing_numbers');
        }
    }
};
