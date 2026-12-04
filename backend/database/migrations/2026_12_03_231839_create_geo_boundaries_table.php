<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HOMI's own boundaries (WP-84, DEC-79): the country, the cities and their districts as multipolygons, with the
 * dataset's source, licence and attribution (Q-DATA-051, `UNVERIFIED` until checked). Loaded by
 * `php artisan geo:load-boundaries`; read by `PostgisPlaceLookup`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('geo_boundaries', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 16);
            $table->string('code', 64);
            $table->string('city_code', 64)->nullable();
            $table->geometry('geom', subtype: 'multipolygon', srid: 4326);
            $table->string('source');
            $table->string('licence');
            $table->string('attribution');
            $table->timestampTz('loaded_at');

            $table->unique(['kind', 'city_code', 'code'])->nullsNotDistinct();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX geo_boundaries_geom_gist ON geo_boundaries USING gist (geom)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('geo_boundaries');
    }
};
