<?php

namespace App\Listeners\Radar;

use App\Enums\Radar\RadarMutationKind;
use App\Events\Radar\RadarSaved;
use App\Models\User;
use App\Services\Ads\AdAttribution;
use App\Services\Ads\MetaAds;

/**
 * The first radar of a user who came by a Meta ad (WP-63, DEC-122): on `RadarSaved` with kind `created` — from the API
 * and the bot's wizard alike, never `reactivated` — `AdAttribution::radarCreated()`, which decides whether it is the
 * user's only radar and whether a click of his still waits for it. Nothing is read while Meta ads are off; a user who
 * is gone is skipped. Synchronous, so the radars are counted at the save: it only queues a job. A failure is reported
 * and never reaches the save, which has committed.
 */
final readonly class ReportFirstRadarToAds
{
    public function __construct(private MetaAds $meta, private AdAttribution $ads) {}

    public function handle(RadarSaved $event): void
    {
        if ($event->kind !== RadarMutationKind::Created) {
            return;
        }

        rescue(function () use ($event): void {
            $user = $this->meta->enabled() ? User::query()->find($event->userId) : null;

            if ($user !== null) {
                $this->ads->radarCreated($user);
            }
        });
    }
}
