<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\OwnerCheckResultFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The evidence of an automatic hold (WP-84 part B): the signal (`check_agent`, `votes_agent`, `votes_fraud`,
 * `votes_rented`) and its counts — never a key, a number or a user id.
 *
 * @property int $id
 * @property string $owner_listing_id
 * @property string $signal
 * @property array<string, int|float> $counts
 * @property string $rule_version
 * @property CarbonImmutable $created_at
 */
class OwnerCheckResult extends Model
{
    /** @use HasFactory<OwnerCheckResultFactory> */
    use HasFactory;

    public const null UPDATED_AT = null;

    protected $fillable = ['owner_listing_id', 'signal', 'counts', 'rule_version'];

    /** @return BelongsTo<OwnerListing, $this> */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(OwnerListing::class, 'owner_listing_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['counts' => 'array', 'created_at' => 'immutable_datetime'];
    }
}
