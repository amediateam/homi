<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DEC-125: what of a seeker's request blocks survives his erasure — the operator's block of his requests
 * (`requests_blocked_at`) and the times of the owners' realtor or late marks within the warning's window
 * (`seeker_marks`, Unix seconds, no owner). Additive, nullable, no index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('erasure_requests', function (Blueprint $table): void {
            $table->timestampTz('requests_blocked_at')->nullable()->after('blocked_at');
            $table->json('seeker_marks')->nullable()->after('requests_blocked_at');
        });
    }

    public function down(): void
    {
        Schema::table('erasure_requests', function (Blueprint $table): void {
            $table->dropColumn(['requests_blocked_at', 'seeker_marks']);
        });
    }
};
