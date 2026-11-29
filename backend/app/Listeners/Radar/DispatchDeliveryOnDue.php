<?php

namespace App\Listeners\Radar;

use App\Events\Delivery\DeliveryDue;
use App\Jobs\Radar\DeliverRadarItems;

/**
 * Answers `DeliveryDue` with the user's delivery job (WP-46). Not queued itself: dispatching costs nothing, and the
 * event already arrives after the commit. A second event while the job waits adds no job (`DeliverRadarItems` is
 * unique per user until it is processed).
 */
final class DispatchDeliveryOnDue
{
    public function handle(DeliveryDue $event): void
    {
        DeliverRadarItems::dispatch($event->userId);
    }
}
