<?php

use App\Services\Radar\RadarSourceBudget;
use Illuminate\Cache\RateLimiter as Limiter;
use Illuminate\Support\Facades\RateLimiter;

/*
 * WP-45, "Before WP-57 switches radars on": the requests of one user race for the source calls of his minute — two
 * tabs, the Mini App and the bot. Each child takes the three calls of one preview round after a shared start time; the
 * bucket stands in the database cache, which the children share (the servers keep it in Redis).
 */

/** A child that takes one preview round of the user's minute from the shared cache; whether it fitted. */
function sourceBudgetTask(int $userId, int $limit, float $startAt): Closure
{
    return static function () use ($userId, $limit, $startAt): bool {
        config(['cache.default' => 'database', 'radar.source_calls_per_minute' => $limit]);
        // The application resolves the limiter at boot, over the array store of the test run.
        app()->forgetInstance(Limiter::class);
        RateLimiter::clearResolvedInstances();

        if ($startAt > microtime(true)) {
            time_sleep_until($startAt);
        }

        return RadarSourceBudget::take($userId, 3);
    };
}

it('lets exactly the rounds that fit through when eight requests of one user take theirs at once', function (): void {
    $startAt = microtime(true) + 2.0;

    $answers = concurrently(array_map(fn (int $copy): Closure => sourceBudgetTask(4101, 15, $startAt), range(1, 8)));

    expect(array_filter($answers))->toHaveCount(5);
});
