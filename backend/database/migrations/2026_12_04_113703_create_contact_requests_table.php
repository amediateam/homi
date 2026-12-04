<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A seeker's contact request on a native owner listing (WP-85, DEC-70): who asks, how many, when and the message, the
 * seeker's Telegram first name of the verified launch data (DEC-76), and the owner's answer with its windows. The texts
 * (`seeker_first_name`, `message`, `move_in`) are erased 90 days after the request closed (`texts_erased_at`); the row
 * keeps its status and times. One request per seeker and listing is open at a time: the partial unique index leaves
 * out the expired ones, so a request after `expired` is a new row (DEV-060).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_requests', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('owner_listing_id')->constrained('owner_listings')->cascadeOnDelete();
            $table->unsignedBigInteger('listing_number');
            $table->foreignId('seeker_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('who', 16);
            $table->smallInteger('people');
            $table->string('move_in', 32)->nullable();
            $table->string('message', 500)->nullable();
            $table->string('seeker_first_name', 64)->nullable();
            $table->string('status', 16);
            $table->string('reason', 16)->nullable();
            $table->string('previous_status', 16)->nullable();
            $table->boolean('agent_marked')->default(false);
            $table->timestampTz('answered_at')->nullable();
            $table->timestampTz('undo_until')->nullable();
            $table->timestampTz('late_until')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('closed_at')->nullable();
            $table->timestampTz('refusal_sent_at')->nullable();
            $table->timestampTz('texts_erased_at')->nullable();
            $table->string('consent_version', 16)->nullable();
            $table->timestampsTz();

            $table->index(['owner_listing_id', 'created_at']);
            $table->index(['seeker_id', 'listing_number', 'created_at']);
            $table->index(['seeker_id', 'created_at']);
            $table->index(['owner_id', 'status']);
            $table->index(['status', 'expires_at']);
        });

        DB::statement("CREATE UNIQUE INDEX contact_requests_one_open_unique ON contact_requests (seeker_id, listing_number) WHERE status <> 'expired'");
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_requests');
    }
};
