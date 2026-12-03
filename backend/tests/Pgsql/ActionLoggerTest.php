<?php

use App\Enums\Analytics\ActionChannel;
use App\Models\ActionLogEntry;
use App\Models\User;
use App\Services\Analytics\ActionLogger;
use Carbon\CarbonImmutable;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/*
 * WP-47, stage A2: `ActionLogger` on PostgreSQL. A month without a partition refuses the insert (SQLSTATE 23514), and
 * on PostgreSQL a failed statement aborts the transaction around it, so the logger writes in a savepoint: the caller's
 * transaction goes on and commits. Only the partitions the migration made are used (the current UTC month and the
 * three after it); nothing here creates one.
 */

beforeEach(function (): void {
    Http::preventStrayRequests();
});

it('answers false for a month without a partition and leaves the caller\'s transaction able to commit', function (): void {
    $user = User::factory()->create();
    $beyond = CarbonImmutable::now()->utc()->startOfMonth()->addMonthsNoOverflow(5);
    $lines = new ArrayObject;
    Log::listen(function (MessageLogged $entry) use ($lines): void {
        $lines[] = [$entry->level, $entry->context];
    });

    DB::transaction(function () use ($user, $beyond): void {
        $logger = app(ActionLogger::class);

        expect($logger->record($user, ActionChannel::App, 'listing_shared', ['listing_id' => 777123], $beyond))->toBeFalse()
            ->and($logger->record($user, ActionChannel::App, 'listing_shared', ['listing_id' => 777124]))->toBeTrue();

        $user->forceFill(['language_code' => 'uz'])->save();
    });

    expect($user->fresh()?->language_code)->toBe('uz')
        ->and(ActionLogEntry::query()->pluck('props')->all())->toBe([['listing_id' => 777124]])
        ->and($lines)->toHaveCount(1)
        ->and($lines[0][0])->toBe('error')
        ->and($lines[0][1]['sqlstate'])->toBe('23514')
        ->and(json_encode($lines[0][1]))->not->toContain('777123');
});

it('stores empty props as {} and nested props as an object', function (): void {
    $user = User::factory()->create();
    $logger = app(ActionLogger::class);

    $logger->record($user, ActionChannel::Bot, 'home_screen_added');
    $logger->record($user, ActionChannel::App, 'app_error', ['error' => ['kind' => 'boot', 'name' => 'Error', 'message' => 'm']]);

    expect(DB::table('user_action_log')->orderBy('id')->selectRaw('props::text as props, jsonb_typeof(props) as type')->get()->map(fn (object $row): array => (array) $row)->all())
        ->toBe([
            ['props' => '{}', 'type' => 'object'],
            ['props' => '{"error": {"kind": "boot", "name": "Error"}}', 'type' => 'object'],
        ]);
});

it('writes many events in one insert on PostgreSQL', function (): void {
    $user = User::factory()->create();

    expect(app(ActionLogger::class)->recordMany($user, ActionChannel::App, [
        ['name' => 'listing_shared', 'props' => ['listing_id' => 1]],
        ['name' => 'follow_prompt_shown'],
    ]))->toBe(2)
        ->and(ActionLogEntry::query()->count())->toBe(2);
});

it('stores {} in jsonb for empty props through the model, as the logger does (follow-up of stage A2)', function (): void {
    $user = User::factory()->create();
    ActionLogEntry::factory()->create(['user_id' => $user->id, 'props' => []]);
    app(ActionLogger::class)->record($user, ActionChannel::App, 'app_opened');

    expect(DB::table('user_action_log')->selectRaw('props::text as stored')->pluck('stored')->all())->toBe(['{}', '{}'])
        ->and(DB::table('user_action_log')->where('props', '=', DB::raw("'{}'::jsonb"))->count())->toBe(2);
});
