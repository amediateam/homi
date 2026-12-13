<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bot_notices', function (Blueprint $table): void {
            $table->boolean('is_photo')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('bot_notices', function (Blueprint $table): void {
            $table->dropColumn('is_photo');
        });
    }
};
