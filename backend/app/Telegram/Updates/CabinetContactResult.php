<?php

namespace App\Telegram\Updates;

/** The cabinet outcome. Only the listing id and the outcome are stored in the ledger. */
final readonly class CabinetContactResult
{
    public function __construct(
        public string $listingId,
        public string $result,
        public ?string $reason = null,
        public ?int $seconds = null,
    ) {}

    /** @return array{listing_id: string, result: string, reason: string|null} */
    public function marker(): array
    {
        return ['listing_id' => $this->listingId, 'result' => $this->result, 'reason' => $this->reason];
    }
}
