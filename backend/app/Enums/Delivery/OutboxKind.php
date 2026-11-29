<?php

namespace App\Enums\Delivery;

/**
 * How an outbox row leaves (WP-46, `radar_outbox.kind`): `instant` as one card at once; `quiet_hold`, an instant match
 * that came in quiet hours and waits for their end; `digest`, a match of a digest radar waiting for the next digest
 * hour. The held and digest rows of one user that share a release time leave together as one digest message.
 */
enum OutboxKind: string
{
    case Instant = 'instant';
    case QuietHold = 'quiet_hold';
    case Digest = 'digest';

    /** Whether the row leaves in a digest message, grouped with the user's other rows of the same release time. */
    public function isHeld(): bool
    {
        return $this !== self::Instant;
    }

    /** The origin the delivered set files for a send of this kind: a held row leaves as a digest message. */
    public function origin(): DeliveryOrigin
    {
        return $this === self::Instant ? DeliveryOrigin::Instant : DeliveryOrigin::Digest;
    }
}
