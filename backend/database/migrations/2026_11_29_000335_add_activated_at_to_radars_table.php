<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a radar last became active (WP-46): written by `App\Services\Radar\RadarService` only when a radar is switched
 * on — created, a paused twin answered (`reactivated`), `setActive(true)` — and by no other save, so the poller can
 * tell a filter set that no radar held through a gap (`PollFilterSet`: baselined again) from one whose radar was
 * merely saved meanwhile (caught up). Null for a radar written before this column, which reads as `created_at`.
 * Additive: a nullable column without a default, no rewrite of the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('radars', function (Blueprint $table): void {
            $table->timestampTz('activated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('radars', function (Blueprint $table): void {
            $table->dropColumn('activated_at');
        });
    }
};
