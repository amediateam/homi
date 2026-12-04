<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\OwnerWaitlistEntryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A user who asked to be told when the cabinet opens (WP-84 part B, BR-API-182): `PUT /owner/waitlist`; deleted with the
 * user (erasure strategy `delete`).
 *
 * @property int $user_id
 * @property CarbonImmutable $created_at
 */
class OwnerWaitlistEntry extends Model
{
    /** @use HasFactory<OwnerWaitlistEntryFactory> */
    use HasFactory;

    public const null UPDATED_AT = null;

    public $incrementing = false;

    protected $table = 'owner_waitlist';

    protected $primaryKey = 'user_id';

    protected $fillable = ['user_id'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}
