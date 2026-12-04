<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DEC-125: what of a seeker's request blocks survives his erasure — the operator's block of his requests
 * (`requests_blocked_at`) and how many owners marked him a realtor or late within the several-owners warning's window
 * (`seeker_marks`, a number, no owner). `privacy:purge-operational` clears the number once the window after the erasure
 * has passed, along the new index on `db_erased_at`. Additive; the table is small.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('erasure_requests', function (Blueprint $table): void {
            $table->timestampTz('requests_blocked_at')->nullable()->after('blocked_at');
            $table->unsignedSmallInteger('seeker_marks')->nullable()->after('requests_blocked_at');
            $table->index('db_erased_at');
        });
    }

    public function down(): void
    {
        Schema::table('erasure_requests', function (Blueprint $table): void {
            $table->dropIndex(['db_erased_at']);
            $table->dropColumn(['requests_blocked_at', 'seeker_marks']);
        });
    }
};
