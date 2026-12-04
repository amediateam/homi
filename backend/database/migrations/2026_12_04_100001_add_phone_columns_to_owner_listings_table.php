<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The owner's number and its window (WP-84 part B): `phone` in E.164, plain and cast by `OwnerPhoneCast`, its author key
 * (WP-42's HMAC, indexed for the checks), the outcome of the last contact (`phone_error`), the rejection of a number
 * (`reject_reason`), the open window of `POST /owner/listings/{id}/phone-request` and the consent of the phone step.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('owner_listings', function (Blueprint $table): void {
            $table->string('phone', 16)->nullable();
            $table->string('phone_author_key', 96)->nullable()->index();
            $table->string('phone_error', 8)->nullable();
            $table->string('reject_reason', 8)->nullable();
            $table->timestampTz('phone_window_until')->nullable();
            $table->timestampTz('phone_consented_at')->nullable();
            $table->string('phone_consent_version', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('owner_listings', function (Blueprint $table): void {
            $table->dropIndex(['phone_author_key']);
            $table->dropColumn(['phone', 'phone_author_key', 'phone_error', 'reject_reason', 'phone_window_until', 'phone_consented_at', 'phone_consent_version']);
        });
    }
};
