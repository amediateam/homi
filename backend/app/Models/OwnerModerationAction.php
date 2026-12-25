<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\OwnerModerationActionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One moderation step of the cabinet (WP-84 part B, SEC-REQ-046): `hold`, `release`, `withdraw`, `restore`,
 * `deny_phone` or `allow_phone`, with the operator (`by`) and the system user. No user link; append-only (a PostgreSQL
 * trigger refuses changes).
 *
 * @property int $id
 * @property string|null $owner_listing_id
 * @property string $action
 * @property string $reason
 * @property string $by
 * @property string $system_user
 * @property CarbonImmutable $created_at
 */
class OwnerModerationAction extends Model
{
    /** @use HasFactory<OwnerModerationActionFactory> */
    use HasFactory;

    public const null UPDATED_AT = null;

    protected $fillable = ['owner_listing_id', 'action', 'reason', 'by', 'system_user'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}
