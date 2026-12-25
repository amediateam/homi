<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HOMI's own reference data (WP-96, DEC-154, DEC-155): the cities with their districts and zones, loaded by
 * `php artisan reference:load`, and the dollar rate that `php artisan reference:refresh-rate` keeps up to date. The
 * `native` driver of the reference capability reads them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reference_cities', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name_ru', 128);
            $table->string('name_uz', 128);
            $table->string('name_en', 128);
            $table->decimal('lat', 9, 6);
            $table->decimal('lon', 9, 6);
            $table->unsignedSmallInteger('zoom');
            $table->boolean('is_region');
            $table->boolean('has_metro');
            $table->json('price_presets');
            $table->unsignedSmallInteger('position');
            $table->timestampsTz();
        });

        Schema::create('reference_areas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('reference_city_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->string('code', 64);
            $table->string('name_ru', 128);
            $table->string('name_uz', 128);
            $table->string('name_en', 128);
            $table->unsignedSmallInteger('position');
            $table->timestampsTz();

            $table->unique(['reference_city_id', 'kind', 'code']);
        });

        Schema::create('exchange_rates', function (Blueprint $table): void {
            $table->id();
            $table->string('currency', 3)->unique();
            $table->decimal('rate', 12, 2);
            $table->date('rated_on');
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');
        Schema::dropIfExists('reference_areas');
        Schema::dropIfExists('reference_cities');
    }
};
