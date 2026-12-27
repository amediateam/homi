<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('channel_phone_denials', function (Blueprint $table): void {
            $table->string('author_key', 96)->primary();
            $table->timestampTz('created_at');
            $table->timestampTz('last_hit_at')->nullable();
        });

        Schema::table('source_channels', function (Blueprint $table): void {
            $table->foreignId('source_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('channel_listings', function (Blueprint $table): void {
            $table->unsignedBigInteger('post_id')->nullable()->change();
        });

        DB::table('channel_listings')->whereNotNull('purged_at')->update(['post_url' => null, 'post_id' => null]);
    }

    public function down(): void
    {
        // A deleted Telegram post id cannot be recovered.
        DB::table('channel_listings')->whereNull('post_id')->update(['post_id' => 0]);
        Schema::table('channel_listings', function (Blueprint $table): void {
            $table->unsignedBigInteger('post_id')->nullable(false)->change();
        });
        Schema::table('source_channels', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('source_id');
        });
        Schema::dropIfExists('channel_phone_denials');
    }
};
