<?php

namespace App\Listeners\Radar;

use App\Events\Radar\RadarSaved;
use App\Models\Radar;
use App\Services\Delivery\FilterSetRegistry;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * Keeps the filter set of a saved radar (WP-46): on `RadarSaved` of any kind, `FilterSetRegistry::sync()` with the
 * radar as it is stored when the listener runs — gone or paused, nothing; active, the set of its present search is
 * inserted when missing. The event names no old search, so the set a replaced search leaves stays until `radar:prune`;
 * `RadarDeleted` names none at all and has no listener here. Queued on `default`, not behind the polls of `radar`: a
 * user's change must not wait for them; a replay finds the set and changes nothing. Whether a set kept while its radars
 * were paused needs a new baseline is `PollFilterSet`'s to decide.
 */
final class SyncFilterSet implements ShouldQueue
{
    public function __construct(private readonly FilterSetRegistry $registry) {}

    public function viaQueue(): string
    {
        return 'default';
    }

    public function handle(RadarSaved $event): void
    {
        $radar = Radar::query()->find($event->radarId);

        if ($radar !== null && $radar->user_id === $event->userId) {
            $this->registry->sync($radar);
        }
    }
}
