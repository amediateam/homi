<?php

namespace App\Models;

use App\Services\Intake\Data\IntakeOutcome;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Stored response of an accepted intake request, replayed for the same Idempotency-Key and body (WP-102).
 *
 * @property int $id
 * @property int $source_id
 * @property string $idempotency_key
 * @property string $request_hash SHA-256 of the body as sent
 * @property int $status_code
 * @property list<ItemResult> $response one result per item
 *
 * @phpstan-import-type ItemResult from IntakeOutcome
 */
class IntakeRequest extends Model
{
    protected $fillable = ['source_id', 'idempotency_key', 'request_hash', 'status_code', 'response'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status_code' => 'integer',
            'response' => 'array',
        ];
    }

    /** @return list<ItemResult> */
    public function results(): array
    {
        return $this->response;
    }

    /**
     * @return BelongsTo<Source, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(Source::class);
    }
}
