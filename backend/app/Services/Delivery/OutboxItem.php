<?php

namespace App\Services\Delivery;

use App\Enums\Delivery\OutboxKind;
use App\Models\RadarOutboxItem;
use App\Services\Listings\ListingPointer;
use Carbon\CarbonImmutable;

/**
 * An outbox row as the sender sees it (WP-46): a snapshot, read when the delivery job listed the user's due items. The
 * outbox reads the row again, under a lock, on every claim and mark, so a stale snapshot decides nothing.
 */
final readonly class OutboxItem
{
    public function __construct(
        public int $id,
        public int $userId,
        public ?string $radarId,
        public ListingPointer $listing,
        public OutboxKind $kind,
        public CarbonImmutable $matchedAt,
        public CarbonImmutable $releaseAt,
        public ?CarbonImmutable $claimedAt = null,
    ) {}

    public function withClaimedAt(CarbonImmutable $claimedAt): self
    {
        return clone ($this, ['claimedAt' => $claimedAt]);
    }

    public static function fromModel(RadarOutboxItem $row): self
    {
        return new self(
            id: $row->id,
            userId: $row->user_id,
            radarId: $row->radar_id,
            listing: new ListingPointer($row->listing_number, $row->source_channel, $row->source_post_id),
            kind: $row->kind,
            matchedAt: $row->matched_at,
            releaseAt: $row->release_at,
            claimedAt: $row->claimed_at,
        );
    }
}
