<?php

namespace App\Telegram\DeepLinks;

use App\Enums\Telegram\StartPayloadKind;

/**
 * A parsed `/start` payload (WP-52, section 2). `raw` is the payload as sent; `storable` is false only for a payload
 * refused by the first rule of the parser (too long, or a character outside `[A-Za-z0-9_-]`) — nothing of it is
 * stored. An `Unknown` payload carries its raw value only.
 */
final readonly class StartPayload
{
    public function __construct(
        public StartPayloadKind $kind,
        public string $raw,
        public bool $storable,
        public ?string $source = null,
        public ?string $tag = null,
        public ?string $seoLang = null,
        public ?string $seoSlice = null,
        public ?string $visitId = null,
        public ?int $listingNumber = null,
    ) {}

    /** The listing of the hand-off (section 3): a listing of an `s_…` payload, or of `l_<n>` while `bot.dev037` is on. */
    public function handoffNumber(bool $appListings): ?int
    {
        return $this->kind === StartPayloadKind::AppListing && ! $appListings ? null : $this->listingNumber;
    }
}
