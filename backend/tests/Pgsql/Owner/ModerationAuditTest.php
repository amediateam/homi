<?php

use App\Models\OwnerModerationAction;
use App\Services\Owner\OwnerModeration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * WP-84 part B, SEC-REQ-046: `owner_moderation_actions` is append-only on PostgreSQL. A trigger refuses an update or a
 * delete of a row; a new row is written as before.
 */

it('refuses to change or delete a recorded moderation action', function (string $change): void {
    app(OwnerModeration::class)->record('01JH0000000000000000000000', 'hold', 'moderator', 'tester');
    $row = OwnerModerationAction::query()->sole();

    expect(fn () => $change === 'update'
        ? DB::table('owner_moderation_actions')->where('id', $row->id)->update(['reason' => 'edited'])
        : DB::table('owner_moderation_actions')->where('id', $row->id)->delete())
        ->toThrow(QueryException::class, 'owner_moderation_actions is append-only');

    expect(OwnerModerationAction::query()->sole()->reason)->toBe('moderator');

    app(OwnerModeration::class)->record('01JH0000000000000000000000', 'release', 'released', 'tester');
    expect(OwnerModerationAction::query()->count())->toBe(2);
})->with(['update', 'delete']);
