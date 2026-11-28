<?php

namespace App\Services\Delivery;

use App\Models\Radar;
use App\Models\RadarFilterSet;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * The distinct searches of the active radars (WP-46, `25` §5, RK-25): one `radar_filter_sets` row per search, so the
 * poller reads the listing source once per search however many users hold it.
 *
 * - `sync()` (the listener of `RadarSaved`, any kind): the set of the radar's present search, when the radar is
 *   active, inserted with an insert that ignores the key — due at once, an empty ring, no baseline. An existing set is
 *   left as it is: its ring, baseline and failures serve every user of the search. One exception: a set that was idle
 *   — kept after its radars were paused, deleted or given other filters, before `prune()` came — has a stale ring, and
 *   its next poll would take up to three pages of old listings for new; it is reset to be baselined again at once. Idle
 *   means, in one statement: no other active radar of its hash, `next_poll_at` more than `radar.poll_interval` in the
 *   past (`radar:poll` moves a live set forward every interval and a failing one into its back-off, but never touches
 *   a set without an active radar), and not polled since the radar's own write (`last_polled_at` before
 *   `radars.updated_at`, or never). So a live set keeps its ring when its only radar is saved again with the same
 *   search (another `posted_days`) and a replay of the save after the poll changes nothing. Sets also fall overdue
 *   while `radar:poll` stops (matching off, the stub driver, the breaker open): a radar saved then as its set's only one
 *   gets a new baseline, and what was published during the stop is not matched for it.
 * - `RadarSaved` names no old search and `RadarDeleted` names none at all, so the set a radar leaves is not removed
 *   here: the poller takes only sets with an active radar (`hasActiveRadar()`, `RadarFilterSet::withActiveRadar()`),
 *   and `prune()` removes the others.
 * - `prune()` (`radar:prune`, daily): deletes the sets whose hash no active radar carries, in one statement, and then
 *   the polygon twins among the rest whose own key no active radar has. Both spare a set written in the last hour
 *   (`updated_at`, which a poll and `sync()` refresh): a radar saved while the statement runs then keeps its set, and
 *   one whose set was removed gets it back from its own `sync()`, which runs after its commit.
 *
 * A set holds no personal data: no user link, no author key.
 */
final readonly class FilterSetRegistry
{
    /** How long after its last write a set without an active radar is spared by `prune()`. */
    private const int PRUNE_GRACE_SECONDS = 3600;

    /** The set of the radar's present search, inserted when missing; null for a paused radar. */
    public function sync(Radar $radar): ?RadarFilterSet
    {
        if (! $radar->active) {
            return null;
        }

        $now = CarbonImmutable::now()->utc();
        $row = new RadarFilterSet([
            ...RadarFilterSet::filterAttributes($radar->searchFilters()),
            'seen_numbers' => [],
            'watermark_at' => null,
            'baseline_at' => null,
            'last_polled_at' => null,
            'next_poll_at' => $now,
            'failures' => 0,
        ]);
        $row->setCreatedAt($now)->setUpdatedAt($now);

        if (RadarFilterSet::query()->insertOrIgnore($row->getAttributes()) === 0) {
            $this->baselineIfIdle($row->key, $radar, $now);
        }

        return RadarFilterSet::query()->find($row->key);
    }

    /** Whether an active radar has the set's search, its polygon as drawn included. */
    public function hasActiveRadar(RadarFilterSet $set): bool
    {
        foreach ($set->activeRadars()->lazyById(200) as $radar) {
            if ($set->holds($radar)) {
                return true;
            }
        }

        return false;
    }

    /** Deletes the sets without an active radar that were not written in the last hour before the moment: how many. */
    public function prune(CarbonImmutable $now): int
    {
        $before = $now->utc()->subSeconds(self::PRUNE_GRACE_SECONDS);
        $deleted = (int) RadarFilterSet::query()->withoutActiveRadar()->where('updated_at', '<', $before)->delete();

        foreach (RadarFilterSet::query()->withActiveRadar()->where('updated_at', '<', $before)->lazyById(500, 'key') as $set) {
            if ($set->searchFilters()->polygonDigest() !== 'none' && ! $this->hasActiveRadar($set)) {
                $deleted += (int) RadarFilterSet::query()->whereKey($set->key)->where('updated_at', '<', $before)->delete();
            }
        }

        return $deleted;
    }

    /** Resets the existing set to be baselined at once when it was idle before the radar's write (see the class). */
    private function baselineIfIdle(string $key, Radar $radar, CarbonImmutable $now): void
    {
        RadarFilterSet::query()->whereKey($key)
            ->where('next_poll_at', '<', $now->subSeconds(Config::integer('radar.poll_interval')))
            ->where(fn ($polled) => $polled->whereNull('last_polled_at')->orWhere('last_polled_at', '<', $radar->updated_at->utc()))
            ->whereNotExists(fn (QueryBuilder $others) => $others->select(DB::raw(1))->from('radars')
                ->whereColumn('radars.filters_hash', 'radar_filter_sets.filters_hash')
                ->where('radars.active', true)
                ->where('radars.id', '<>', $radar->id))
            ->update(['seen_numbers' => '[]', 'watermark_at' => null, 'baseline_at' => null, 'failures' => 0, 'next_poll_at' => $now, 'updated_at' => $now]);
    }
}
