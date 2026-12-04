<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The legacy medians harvested from fetched cards (WP-84 part B, `HarvestMedian`): one row per city, district (empty
 * for the city scope), rooms and deal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('harvested_medians', function (Blueprint $table): void {
            $table->string('city', 64);
            $table->string('district_code', 64)->default('');
            $table->smallInteger('rooms');
            $table->string('deal', 16);
            $table->integer('value_usd');
            $table->integer('n');
            $table->date('updated');
            $table->timestampTz('harvested_at');
            $table->primary(['city', 'district_code', 'rooms', 'deal']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('harvested_medians');
    }
};
