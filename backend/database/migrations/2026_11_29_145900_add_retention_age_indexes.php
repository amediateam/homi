<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The age columns `privacy:purge-operational` walks its batches along (WP-47, review fix round 1; config/retention.php):
 * `listing_votes.created_at` (report details nulled after 180 days), `listing_refs.gone_at` (gone listings deleted after
 * 90 days), `vote_decisions.created_at` (deleted after 3 years) and `author_marks.realtor_marked_at` and `created_at`
 * (a `phone:` author's mark deleted 3 years after its last mark, else after its creation). Each read of the purge is
 * `where <age> < ? order by <age> limit <batch>`, which these indexes serve.
 *
 * Locks: a plain `CREATE INDEX` takes SHARE on its table (writes wait, reads go on) for as long as it builds. The tables
 * of WP-42 and WP-44 are new and hold few rows anywhere they exist, so the build is short; a table that
 * had grown would need `CREATE INDEX CONCURRENTLY` outside the migration's transaction instead.
 *
 * Rollback: drops the five indexes; the purge then walks its batches by scanning.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listing_votes', fn (Blueprint $table) => $table->index('created_at'));
        Schema::table('listing_refs', fn (Blueprint $table) => $table->index('gone_at'));
        Schema::table('vote_decisions', fn (Blueprint $table) => $table->index('created_at'));
        Schema::table('author_marks', function (Blueprint $table): void {
            $table->index('realtor_marked_at');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('listing_votes', fn (Blueprint $table) => $table->dropIndex(['created_at']));
        Schema::table('listing_refs', fn (Blueprint $table) => $table->dropIndex(['gone_at']));
        Schema::table('vote_decisions', fn (Blueprint $table) => $table->dropIndex(['created_at']));
        Schema::table('author_marks', function (Blueprint $table): void {
            $table->dropIndex(['realtor_marked_at']);
            $table->dropIndex(['created_at']);
        });
    }
};
