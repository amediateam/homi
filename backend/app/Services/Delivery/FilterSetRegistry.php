<?php

namespace App\Services\Delivery;

use App\Models\Radar;
use App\Models\RadarFilterSet;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * The distinct searches of the active radars (WP-46, `25` §5, RK-25): one `radar_filter_sets` row per search, so the
 * poller reads the listing source once per search however many users hold it.
 *
 * - `sync()` (the listener of `RadarSaved`, any kind): the set of the radar's present search, when the radar is active,
 *   inserted with an insert that ignores the key — due at once, an empty ring, no baseline. An existing set is left as
 *   it is: its ring, baseline and failures serve every user of the search. Whether a set kept while none of its radars
 *   was active needs a new baseline is `PollFilterSet`'s to decide, from when its radars became active
 *   (`Radar::activatedAt()`): `radar:poll` may move the set before this listener runs, so the listener cannot tell an
 *   idle set by its `next_poll_at`.
 * - `RadarSaved` names no old search and `RadarDeleted` names none at all, so the set a radar leaves is not removed
 *   here: the poller takes only sets with an active radar (`hasActiveRadar()`, `RadarFilterSet::withActiveRadar()`),
 *   and `prune()` removes the others.
 * - `prune()` (`radar:prune`, daily): deletes the sets whose hash no active radar carries, in one statement, and then
 *   the polygon twins among the rest whose own key no active radar has. Both spare a set written in the last hour
 *   (`updated_at`, which every poll writes, and `sync()` when it inserts the set): a radar saved while the statement
 *   runs then keeps its set, and one whose set was removed gets it back from its own `sync()`, which runs after its
 *   commit.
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

        RadarFilterSet::query()->insertOrIgnore($row->getAttributes());

        return RadarFilterSet::query()->find($row->key);
    }

    /**
     * Whether an active radar has the set's search, its polygon as drawn included. A radar whose stored filters do not
     * read holds no set (the matcher logs it when it fans out).
     */
    public function hasActiveRadar(RadarFilterSet $set): bool
    {
        foreach ($set->activeRadars()->lazyById(200) as $radar) {
            if (self::holds($set, $radar)) {
                return true;
            }
        }

        return false;
    }

    /** `RadarFilterSet::holds()`, false for a radar whose stored filters do not read. */
    public static function holds(RadarFilterSet $set, Radar $radar): bool
    {
        try {
            return $set->holds($radar);
        } catch (UnexpectedValueException|InvalidArgumentException) {
            return false;
        }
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
}
