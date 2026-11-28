<?php

namespace App\Events\Delivery;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A user has outbox rows that may leave now (WP-46): raised by `DeliveryPlanner` when a row it planned or moved is due
 * at once, only after the transaction commits, so the delivery job never looks for a row that is not there yet.
 * `DispatchDeliveryOnDue` answers it with `DeliverRadarItems`. It carries the internal user id only.
 */
final class DeliveryDue implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly int $userId) {}
}
