<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The distinct filter sets of the active radars (WP-46, `25` §5): HOMI polls the listing source once per set, so the
 * same search of many users costs one poll (RK-25). `key` is `App\Models\RadarFilterSet::keyFor()` — SHA-256 of the
 * canonical `filters_hash` and the polygon as drawn — because the hash sorts the polygon's vertices and two areas
 * through the same vertices would share it; `filters_hash` has its own index for the radars that carry it. `filters`
 * is the 25-key object with `posted_days` null; `city` and `deal` repeat it. `seen_numbers` is the ring of the newest
 * listing numbers seen (`radar.seen_ring`), `watermark_at` the newest posting time a poll has read (a listing posted
 * well before it is not new, even when its number is not in the ring), `baseline_at` the first poll, `next_poll_at`
 * when the poller takes the set next, `failures` the source failures in a row (the back-off). No user link: a set
 * holds no personal data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('radar_filter_sets', function (Blueprint $table): void {
            $table->char('key', 64)->primary();
            $table->char('filters_hash', 64)->index();
            $table->json('filters');
            $table->string('city', 64);
            $table->string('deal', 16);
            $table->json('seen_numbers');
            $table->timestampTz('watermark_at')->nullable();
            $table->timestampTz('baseline_at')->nullable();
            $table->timestampTz('last_polled_at')->nullable();
            $table->timestampTz('next_poll_at')->index();
            $table->smallInteger('failures')->default(0);
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('radar_filter_sets');
    }
};
