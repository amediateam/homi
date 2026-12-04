<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The opens of an owner listing's card per day in Asia/Tashkent (WP-84): the source of `stats.daily`. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_listing_opens', function (Blueprint $table): void {
            $table->foreignUlid('owner_listing_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->integer('opens')->default(0);

            $table->primary(['owner_listing_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_listing_opens');
    }
};
