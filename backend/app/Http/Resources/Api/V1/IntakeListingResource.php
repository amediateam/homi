<?php

namespace App\Http\Resources\Api\V1;

use App\Models\SourceListing;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A collector's listing as HOMI holds it (WP-102). */
class IntakeListingResource extends JsonResource
{
    public function __construct(private readonly SourceListing $listing)
    {
        parent::__construct($listing);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->listing->id,
            'external_id' => $this->listing->external_id,
            'source_version' => $this->listing->source_version,
            'status' => $this->listing->status,
            'first_seen_at' => $this->listing->first_seen_at->toIso8601String(),
            'last_event_at' => $this->listing->last_event_at->toIso8601String(),
        ];
    }
}
