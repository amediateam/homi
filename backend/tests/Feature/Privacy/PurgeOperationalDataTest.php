<?php

use App\Enums\Personal\ReportDetail;
use App\Enums\Personal\ReportReason;
use App\Models\AuthorMark;
use App\Models\ErasedSeekerLimit;
use App\Models\ListingRef;
use App\Models\ListingVote;
use App\Models\VoteDecision;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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

it('deletes a vote decision three years after it was made, and keeps a younger one', function (): void {
    $young = VoteDecision::factory()->create(['created_at' => now()->subDays(1095)->addSecond()]);
    $old = VoteDecision::factory()->create(['created_at' => now()->subDays(1095)->subSecond()]);

    $this->artisan('privacy:purge-operational')->expectsOutputToContain('vote_decisions: 1 rows deleted.')->assertSuccessful();

    expect(VoteDecision::query()->pluck('id')->all())->toBe([$young->id])
        ->and($old->fresh())->toBeNull();
});

it('deletes a phone author mark three years after its last mark, or after its creation without one, and keeps other keys', function (): void {
    $young = AuthorMark::factory()->create(['realtor_marked_at' => now()->subDays(1095)->addSecond(), 'created_at' => now()->subDays(2000)]);
    $old = AuthorMark::factory()->create(['realtor_marked_at' => now()->subDays(1095)->subSecond(), 'created_at' => now()->subDays(2000)]);
    $lockYoung = AuthorMark::factory()->create(['realtor_marked_at' => null, 'source' => null, 'created_at' => now()->subDays(1095)->addSecond()]);
    $lockOld = AuthorMark::factory()->create(['realtor_marked_at' => null, 'source' => null, 'created_at' => now()->subDays(1095)->subSecond()]);
    $legacy = AuthorMark::factory()->create(['author_key' => 'legacy:42', 'realtor_marked_at' => now()->subDays(2000), 'created_at' => now()->subDays(2000)]);

    $this->artisan('privacy:purge-operational')->expectsOutputToContain('author_marks: 2 rows deleted.')->assertSuccessful();

    expect(AuthorMark::query()->orderBy('author_key')->pluck('author_key')->all())
        ->toBe(collect([$young, $lockYoung, $legacy])->pluck('author_key')->sort()->values()->all())
        ->and($old->fresh())->toBeNull()
        ->and($lockOld->fresh())->toBeNull();
});

it('deletes what limits an erased seeker at its own end, the day\'s requests and an owner\'s block alike', function (): void {
    $gone = [
        ErasedSeekerLimit::factory()->requestsOfDay(3)->create(['expires_at' => now()->subSecond()]),
        ErasedSeekerLimit::factory()->create(['expires_at' => now()->subSecond()]),
    ];
    $counting = [
        ErasedSeekerLimit::factory()->requestsOfDay(3)->create(['expires_at' => now()->addMinute()]),
        ErasedSeekerLimit::factory()->create(['expires_at' => now()->addMinute()]),
    ];

    $this->artisan('privacy:purge-operational')->expectsOutputToContain('erased_seeker_limits: 2 rows deleted.')->assertSuccessful();

    expect(ErasedSeekerLimit::query()->orderBy('id')->pluck('id')->all())->toBe(array_column($counting, 'id'))
        ->and(ErasedSeekerLimit::query()->find(array_column($gone, 'id')))->toBeEmpty();
});

it('walks each rule in batches by its indexed age column', function (): void {
    config(['retention.batch' => 2]);
    ListingRef::factory()->count(3)->create(['gone_at' => now()->subDays(91)]);
    $selects = [];
    DB::listen(function (QueryExecuted $query) use (&$selects): void {
        if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'listing_refs')) {
            $selects[] = $query->sql;
        }
    });

    $this->artisan('privacy:purge-operational')->expectsOutputToContain('listing_refs: 3 rows deleted.')->assertSuccessful();

    expect($selects)->not->toBe([])
        ->and(array_filter($selects, fn (string $sql): bool => ! str_contains($sql, 'order by "gone_at"')))->toBe([]);

    foreach (['listing_votes' => 'created_at', 'listing_refs' => 'gone_at', 'vote_decisions' => 'created_at', 'author_marks' => 'realtor_marked_at'] as $table => $column) {
        expect(collect(Schema::getIndexes($table))->contains(fn (array $index): bool => $index['columns'][0] === $column))->toBeTrue("{$table}.{$column} has no index.");
    }

    expect(collect(Schema::getIndexes('author_marks'))->contains(fn (array $index): bool => $index['columns'][0] === 'created_at'))->toBeTrue();
});

it('schedules every tool the retention registry names as an executor, or names WP-50 for it', function (): void {
    $scheduled = collect(app(Schedule::class)->events())->map(fn ($event): string => (string) $event->command)->implode("\n");
    $missing = [];

    foreach (config('retention.tables') as $table => $entry) {
        $executor = $entry['rule']['executor'] ?? null;

        if (is_string($executor) && ! str_contains($scheduled, $executor) && ($entry['rule']['scheduled_by'] ?? null) !== 'WP-50') {
            $missing[] = "{$table}: {$executor}";
        }
    }

    expect($missing)->toBe([])
        ->and(config('retention.tables.telegram_updates.rule.scheduled_by'))->toBe('WP-50');
});

it('runs the framework\'s pruning tools daily between 04:00 and 05:00 in Tashkent on one server', function (string $command): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, $command));

    expect($event)->not->toBeNull("{$command} is not scheduled.")
        ->and($event->timezone)->toBe('Asia/Tashkent')
        ->and($event->onOneServer)->toBeTrue()
        ->and(preg_match('/^\d{1,2} 4 \* \* \*$/', $event->expression))->toBe(1);
})->with(['telescope:prune --hours=48', 'queue:prune-failed --hours=168', 'queue:prune-batches --hours=168', 'auth:clear-resets']);
