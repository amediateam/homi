<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The photos of an owner listing (WP-84, "Photos"): a row is a reference to an original of `HashedUploader` on the
 * private disk (`originals/{sha256}.{ext}`), which identical uploads share; the original goes with its last reference.
 * `version` is the first 8 hex of the original's SHA-256, the `?v=` of the public copies.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_listing_photos', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('owner_listing_id')->constrained()->cascadeOnDelete();
            $table->smallInteger('position');
            $table->string('original_path');
            $table->char('version', 8);
            $table->timestampsTz();

            $table->unique(['owner_listing_id', 'position']);
            $table->index('original_path');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_listing_photos');
    }
};
