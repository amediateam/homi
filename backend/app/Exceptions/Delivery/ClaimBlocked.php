<?php

namespace App\Exceptions\Delivery;

use RuntimeException;
use Throwable;

/**
 * A claim of the radar outbox waited longer than `delivery.claim_lock_timeout_ms` for a lock (WP-46; PostgreSQL's
 * SQLSTATE `55P03`): its transaction rolled back, so the row is as it was, and the claims its send had taken are given
 * back. The delivery job ends its run and runs again a few seconds later rather than outlive the moment of its claims
 * (DEC-114). It carries the outbox row's id, nothing personal.
 */
final class ClaimBlocked extends RuntimeException
{
    public function __construct(public readonly int $itemId, ?Throwable $previous = null)
    {
        parent::__construct("A radar claim waited past its lock timeout (outbox row {$itemId}).", previous: $previous);
    }
}
