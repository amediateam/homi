<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The owner listings (WP-84, DEC-70): HOMI's own listings, a ULID from the first draft and a number from the first
 * publish (the sequence `owner_listing_numbers` from `owner.native_number_floor`; `NativeNumbers`). `location` is the
 * true point (5 decimals), returned only to its owner; `shown_location` the point every public use reads
 * (SEC-REQ-052). Part B of WP-84 adds the phone window's columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_listings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('number')->nullable()->unique();
            $table->string('status', 16)->default('draft');
            $table->timestampTz('withdrawn_at')->nullable();
            $table->timestampTz('held_at')->nullable();
            $table->timestampTz('hold_reminded_at')->nullable();
            $table->string('hold_reason', 16)->nullable();
            $table->string('withdraw_reason', 32)->nullable();
            $table->char('photo_token', 20)->nullable();
            $table->char('photo_set', 64)->nullable();
            $table->json('paused_edits')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('left_feed_at')->nullable();
            $table->timestampTz('purged_at')->nullable();
            $table->string('city', 64)->nullable();
            $table->string('district_code', 64)->nullable();
            $table->string('landmark', 120)->nullable();
            $table->geography('location', subtype: 'point', srid: 4326)->nullable();
            $table->geography('shown_location', subtype: 'point', srid: 4326)->nullable();
            $table->boolean('room')->default(false);
            $table->smallInteger('rooms')->nullable();
            $table->smallInteger('floor')->nullable();
            $table->smallInteger('floors_total')->nullable();
            $table->decimal('area_m2', 7, 1)->nullable();
            $table->bigInteger('price')->nullable();
            $table->char('currency', 3)->default('USD');
            $table->integer('price_usd')->nullable();
            $table->string('renovation', 32)->nullable();
            $table->boolean('furniture')->nullable();
            $table->boolean('pets')->nullable();
            $table->json('tenants');
            $table->text('description')->nullable();
            $table->string('contact_mode', 8)->default('request');
            $table->timestampsTz();

            $table->index(['user_id', 'created_at']);
        });

        // The rows of the feed (WP-86 reads them by city): active, neither held nor withdrawn.
        DB::statement("CREATE INDEX owner_listings_listed_city_status_index ON owner_listings (city, status) WHERE status = 'active' AND held_at IS NULL AND withdrawn_at IS NULL");

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX owner_listings_shown_location_gist ON owner_listings USING gist (shown_location)');

            $floor = Config::integer('owner.native_number_floor');
            DB::statement("CREATE SEQUENCE IF NOT EXISTS owner_listing_numbers AS bigint START WITH {$floor} MINVALUE {$floor}");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_listings');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP SEQUENCE IF EXISTS owner_listing_numbers');
        }
    }
};
