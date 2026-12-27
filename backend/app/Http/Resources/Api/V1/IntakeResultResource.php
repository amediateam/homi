<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\IntakeItemStatus;
use App\Services\Intake\Data\IntakeOutcome;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What became of one pushed item (WP-102).
 *
 * @phpstan-import-type ItemResult from IntakeOutcome
 */
class IntakeResultResource extends JsonResource
{
    /** @param  ItemResult  $result */
    public function __construct(private readonly array $result)
    {
        parent::__construct($result);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            /** @var string|null as it was sent; `null` when the item had none */
            'external_id' => $this->result['external_id'],
            /** @var string|null HOMI's id of the listing; `null` for a rejected item */
            'id' => $this->result['id'],
            'status' => IntakeItemStatus::from($this->result['status']),
            /** @var array<string, list<string>>|null field => messages, for a rejected item */
            'errors' => $this->result['errors'],
        ];
    }
}
