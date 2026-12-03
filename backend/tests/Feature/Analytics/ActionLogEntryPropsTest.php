<?php

use App\Enums\Analytics\ActionChannel;
use App\Models\ActionLogEntry;
use App\Models\User;
use App\Services\Analytics\ActionLogger;
use Illuminate\Support\Facades\DB;

/*
 * WP-47 (follow-up of stage A2): the model stores `props` as the logger does — a JSON object, `{}` when empty, never
 * the list `[]` — and reads it as an array. Runs on SQLite and, with the suite on PostgreSQL, on `jsonb`;
 * `tests/Pgsql/ActionLoggerTest.php` repeats it there.
 */

it('stores {} for empty props through the model, as the logger and the column default do', function (): void {
    $user = User::factory()->create();
    $model = ActionLogEntry::factory()->create(['user_id' => $user->id, 'props' => []]);
    app(ActionLogger::class)->record($user, ActionChannel::App, 'app_opened');
    DB::table('user_action_log')->insert(['user_id' => $user->id, 'channel' => 'app', 'name' => 'app_opened', 'created_at' => now()]);

    $stored = DB::table('user_action_log')->orderBy('id')->pluck('props')->map(fn (mixed $json): string => (string) json_encode(json_decode((string) $json)))->all();

    expect($stored)->toBe(['{}', '{}', '{}'])
        ->and($model->fresh()?->props)->toBe([]);
});

it('stores and reads nested props as an object', function (): void {
    $entry = ActionLogEntry::factory()->create(['props' => ['screen' => 'feed', 'error' => ['kind' => 'render']]]);

    expect(json_decode((string) DB::table('user_action_log')->value('props'), true))->toEqual(['error' => ['kind' => 'render'], 'screen' => 'feed'])
        ->and($entry->fresh()?->props)->toEqual(['screen' => 'feed', 'error' => ['kind' => 'render']]);
});
