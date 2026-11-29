<?php

use App\Enums\Personal\ReportDetail;
use App\Enums\Personal\ReportReason;
use App\Models\ListingRef;
use App\Models\ListingVote;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Date;

/*
 * WP-47, "Retention" (time travel): each rule `privacy:purge-operational` applies itself leaves data at its age − 1 s
 * and removes or redacts it at its age + 1 s; the other rules are only named with their executor. Batches walk the
 * primary key.
 */

beforeEach(function (): void {
    Date::setTestNow('2026-11-29 01:00:00');
});

it('sets a report detail to null once older than 180 days, and keeps the vote', function (): void {
    $young = ListingVote::factory()->create(['reason' => ReportReason::WrongData, 'detail' => ReportDetail::Price, 'created_at' => now()->subDays(180)->addSecond()]);
    $old = ListingVote::factory()->create(['reason' => ReportReason::WrongData, 'detail' => ReportDetail::Price, 'created_at' => now()->subDays(180)->subSecond()]);

    $this->artisan('privacy:purge-operational')->expectsOutputToContain('listing_votes: 1 rows redacted.')->assertSuccessful();

    expect($young->fresh()?->detail)->not->toBeNull()
        ->and($old->fresh()?->detail)->toBeNull()
        ->and($old->fresh())->not->toBeNull();
});

it('deletes a listing ref gone more than 90 days ago, and keeps one gone less long or not gone', function (): void {
    $young = ListingRef::factory()->create(['gone_at' => now()->subDays(90)->addSecond()]);
    $old = ListingRef::factory()->create(['gone_at' => now()->subDays(90)->subSecond()]);
    $live = ListingRef::factory()->create(['gone_at' => null]);

    $this->artisan('privacy:purge-operational')->expectsOutputToContain('listing_refs: 1 rows deleted.')->assertSuccessful();

    expect($young->fresh())->not->toBeNull()
        ->and($old->fresh())->toBeNull()
        ->and($live->fresh())->not->toBeNull();
});

it('works through more rows than one batch', function (): void {
    config(['retention.batch' => 2]);
    ListingRef::factory()->count(5)->create(['gone_at' => now()->subDays(91)]);
    ListingRef::factory()->create(['gone_at' => now()->subDays(89)]);

    $this->artisan('privacy:purge-operational')->expectsOutputToContain('listing_refs: 5 rows deleted.')->assertSuccessful();

    expect(ListingRef::query()->count())->toBe(1);
});

it('names the executor of every rule it does not apply', function (): void {
    $this->artisan('privacy:purge-operational')
        ->expectsOutputToContain('user_action_log: applied by partitions:drop-expired.')
        ->expectsOutputToContain('radar_outbox: applied by radar:prune.')
        ->expectsOutputToContain('personal_access_tokens: applied by sanctum:prune-expired.')
        ->expectsOutputToContain('telegram_updates: applied by model:prune.')
        ->assertSuccessful();
});

it('is scheduled daily at 04:30 in Tashkent on one server', function (): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'privacy:purge-operational'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('30 4 * * *')
        ->and($event->timezone)->toBe('Asia/Tashkent')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue();
});
