<?php

namespace App\Console\Commands\Radar;

use App\Enums\SourceDriver;
use App\Exceptions\Sources\SourceUnavailable;
use App\Jobs\Radar\PollFilterSet;
use App\Models\RadarFilterSet;
use App\Services\Sources\Legacy\LegacyBreaker;
use App\Services\Sources\SourceSelector;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;

/**
 * `radar:poll` (WP-46, `25` §5), scheduled every minute on one server without overlapping: one `PollFilterSet` per
 * filter set that is due, so the same search of many users costs one source call per interval (RK-25).
 *
 * 1. It stops — writes nothing, dispatches nothing, exits successfully — while `radar.matching_enabled` is off, while
 *    `source.listings.feed` resolves to `stub` for a system context (no user) or to no usable driver at all (the
 *    matcher never runs on stub data, RK-27), while the feed is legacy's on its fixtures (`legacy.fake`, which the
 *    local and test environments default to: fixture listings are demo data too, and their numbers would stay in the
 *    rings and the ledger of real users), and while the feed is legacy's and the legacy breaker is open
 *    (`LegacyBreaker::isOpen()`, which only reads; once its time is up the polls go on and one of them can be the probe).
 * 2. The sets with `next_poll_at` at or before now whose hash an active radar carries
 *    (`RadarFilterSet::withActiveRadar()`), the longest due first, at most `radar.poll_budget_per_minute` (60). A set
 *    without an active radar is not taken and waits for `radar:prune`; a polygon twin of an active radar's search is
 *    taken and its job finds no radar of its own (`FilterSetRegistry::hasActiveRadar()`).
 * 3. Each set's `next_poll_at` moves to now + `radar.poll_interval` (300 s) + up to 30 s of jitter, so polls spread
 *    out; then its job is dispatched on the queue `radar`, unique per set for 300 s, delayed by its place in the run ×
 *    60 / the budget seconds: the run's polls spread over the minute instead of arriving at once, so they stay inside
 *    the background share of the legacy limiter (2 calls a second by default). A failing poll sets its own back-off.
 */
#[Signature('radar:poll')]
#[Description('Dispatch the poll of every due radar filter set, within the budget, unless matching cannot run')]
class PollRadars extends Command
{
    /** The most seconds of jitter added to the interval. */
    private const int JITTER = 30;

    public function handle(SourceSelector $selector, LegacyBreaker $breaker): int
    {
        $stop = $this->stopReason($selector, $breaker);

        if ($stop !== null) {
            $this->components->info($stop);

            return self::SUCCESS;
        }

        $now = CarbonImmutable::now()->utc();
        $interval = Config::integer('radar.poll_interval');
        $sets = RadarFilterSet::query()->withActiveRadar()->where('next_poll_at', '<=', $now)
            ->orderBy('next_poll_at')->orderBy('key')->limit(max(0, Config::integer('radar.poll_budget_per_minute')))->get();

        $budget = max(1, Config::integer('radar.poll_budget_per_minute'));

        foreach ($sets->values() as $index => $set) {
            $set->forceFill(['next_poll_at' => $now->addSeconds($interval + random_int(0, self::JITTER))])->save();
            PollFilterSet::dispatch($set->key)->delay(intdiv($index * 60, $budget));
        }

        $this->components->info("Radar polls dispatched for {$sets->count()} filter sets.");

        return self::SUCCESS;
    }

    /** Why nothing is polled this minute, or null when the polls may run. */
    private function stopReason(SourceSelector $selector, LegacyBreaker $breaker): ?string
    {
        if (! Config::boolean('radar.matching_enabled')) {
            return 'Radar matching is off (RADAR_MATCHING_ENABLED): nothing is polled.';
        }

        try {
            $driver = $selector->driverFor('source.listings.feed', null);
        } catch (SourceUnavailable) {
            return 'The listing feed has no usable driver: nothing is polled.';
        }

        if ($driver === SourceDriver::Stub) {
            return 'The listing feed answers from the stub driver: radars are never matched on stub data.';
        }

        if ($driver === SourceDriver::Legacy && Config::boolean('legacy.fake')) {
            return 'The listing feed answers from the legacy fixtures (LEGACY_FAKE): radars are never matched on them.';
        }

        if ($driver === SourceDriver::Legacy && $breaker->isOpen()) {
            return 'The legacy breaker is open: nothing is polled this minute.';
        }

        return null;
    }
}
