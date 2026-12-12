<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A user's own phone number confirmed through `/owner` (WP-56, BR-BOT-081, SEC-REQ-036, SEC-REQ-037): one row per user
 * with only the keyed hash of the number (`PhoneHmac`, HMAC-SHA-256 with `PHONE_HMAC_PEPPER`, WP-50), the date of the
 * confirmation and the version of the consent notice (the `/owner` intro) the user saw (`consent_version`,
 * `bot.owner_consent_version`; security review S7) — no number, no name, no contact payload. `phone_hmac` is indexed for the comparison with a listing's
 * hash once a listing source supplies one (Q-API-062). Gone with the user (the erasure registry of WP-47; the cascade
 * is the last guard).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_verifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->char('phone_hmac', 64)->index();
            $table->timestampTz('verified_at');
            $table->string('consent_version', 32);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_verifications');
    }
};
