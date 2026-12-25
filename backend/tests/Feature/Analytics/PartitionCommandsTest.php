<?php

use App\Models\ActionLogEntry;
use App\Services\Analytics\PartitionManager;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

/*
 * WP-47, stage A1: the partition commands and their schedule. This suite runs on SQLite locally and on PostgreSQL in
 * the backend CI, inside the transaction of `RefreshDatabase`. On SQLite the action log has no partitions and
 * `partitions:drop-expired` deletes the rows older than `retention_days` (145); on PostgreSQL a row that old has no
 * partition to land in, and a drop cannot run inside a transaction, so there the tests check that the migration's partitions
 * are all there and nothing is dropped, on the real clock (the migration made the partitions of the real month). The partitions themselves are tested in `tests/Pgsql/ActionLogPartitionTest`.
 */

it('deletes the action log rows older than 145 days on SQLite and keeps the younger ones', function (): void {
    if (DB::getDriverName() === 'pgsql') {
        $row = ActionLogEntry::factory()->create();

        $this->artisan('partitions:drop-expired')->expectsOutputToContain('user_action_log: nothing has expired.')->assertSuccessful();

        expect(ActionLogEntry::query()->whereKey($row->id)->exists())->toBeTrue()
            ->and(app(PartitionManager::class)->partitions('user_action_log'))->toHaveCount(4);

        return;
    }

    Date::setTestNow('2026-11-29 04:20:00');
    $now = CarbonImmutable::now();
    $expired = ActionLogEntry::factory()->at($now->subDays(145)->subSecond())->create();
    $kept = ActionLogEntry::factory()->at($now->subDays(145)->addSecond())->create();

    $this->artisan('partitions:drop-expired')->expectsOutputToContain('user_action_log: deleted 1 rows.')->assertSuccessful();

    expect(ActionLogEntry::query()->pluck('id')->all())->toBe([$kept->id])
        ->and(ActionLogEntry::query()->whereKey($expired->id)->exists())->toBeFalse();
});

it('creates nothing when every partition exists, and nothing at all on SQLite', function (): void {
    $this->artisan('partitions:ensure')->expectsOutputToContain('user_action_log: no partition to create.')->assertSuccessful();

    $expected = DB::getDriverName() === 'pgsql' ? 4 : 0;

    expect(app(PartitionManager::class)->partitions('user_action_log'))->toHaveCount($expected);
});

it('stores an action log row with its properties and receipt time and no updated_at', function (): void {
    $row = ActionLogEntry::factory()->create(['name' => 'return_prompt_shown', 'props' => ['n' => 12, 'custom' => true]]);
    $fresh = ActionLogEntry::query()->findOrFail($row->id);

    expect($fresh->props)->toBe(['n' => 12, 'custom' => true])
        ->and($fresh->created_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and($fresh->getAttributes())->not->toHaveKey('updated_at');
});

it('refuses a table that is not listed in config/partitions.php or whose name could carry SQL', function (string $table): void {
    expect(fn () => app(PartitionManager::class)->ensure($table, 3))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(PartitionManager::class)->dropExpired($table, 180))->toThrow(InvalidArgumentException::class);
})->with(['users', 'user_action_log; drop table users', 'User_Action_Log', '']);

it('refuses a negative months ahead and a retention under one day', function (): void {
    expect(fn () => app(PartitionManager::class)->ensure('user_action_log', -1))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(PartitionManager::class)->dropExpired('user_action_log', 0))->toThrow(InvalidArgumentException::class);
});

it('names a partition after the UTC month of the moment', function (): void {
    expect(PartitionManager::partitionName('user_action_log', CarbonImmutable::parse('2026-12-01 03:00:00', 'Asia/Tashkent')))
        ->toBe('user_action_log_y2026m11')
        ->and(PartitionManager::partitionName('user_action_log', CarbonImmutable::parse('2027-01-01 00:00:00', 'UTC')))
        ->toBe('user_action_log_y2027m01');
});

it('schedules both partition commands daily in the quiet hours of Tashkent, without overlapping, on one server', function (string $command, string $expression): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, $command));

    expect($event)->not->toBeNull()
        ->and($event?->expression)->toBe($expression)
        ->and($event?->timezone)->toBe('Asia/Tashkent')
        ->and($event?->withoutOverlapping)->toBeTrue()
        ->and($event?->expiresAt)->toBe(30)
        ->and($event?->onOneServer)->toBeTrue();
})->with([
    ['partitions:ensure', '50 3 * * *'],
    ['partitions:drop-expired', '20 4 * * *'],
]);
