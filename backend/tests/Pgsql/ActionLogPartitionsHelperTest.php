<?php

use App\Enums\Analytics\ActionChannel;
use App\Models\User;
use App\Services\Analytics\ActionLogger;
use App\Services\Analytics\PartitionManager;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Tests\Support\ActionLogPartitions;

/*
 * WP-47, review fix round 1 (P-L5): a test that freezes a fixed date and writes the action log covers that month's
 * partition on PostgreSQL first (`ActionLogPartitions::cover()`), so it does not depend on the real month of the run.
 */

afterEach(function (): void {
    if (! isset($this->app)) {
        return;
    }

    Date::setTestNow();
    $first = CarbonImmutable::now()->utc()->startOfMonth();
    $keep = array_map(fn (int $month): string => PartitionManager::partitionName('user_action_log', $first->addMonthsNoOverflow($month)), range(0, 3));

    foreach (array_column(DB::select("select relname from pg_class where relkind = 'r' and relname ~ '^user_action_log_y'"), 'relname') as $table) {
        if (! in_array($table, $keep, true)) {
            DB::statement("drop table \"{$table}\"");
        }
    }
});

it('writes the action log at a frozen month outside the created partitions once the helper covers it', function (): void {
    Date::setTestNow(CarbonImmutable::now()->utc()->startOfMonth()->subMonthsNoOverflow(7)->addDays(3));
    $user = User::factory()->telegram()->create();
    $logger = app(ActionLogger::class);

    expect($logger->record($user, ActionChannel::App, 'listing_shared', ['listing_id' => 1]))->toBeFalse();

    ActionLogPartitions::cover(now());

    expect($logger->record($user, ActionChannel::App, 'listing_shared', ['listing_id' => 1]))->toBeTrue();
});
