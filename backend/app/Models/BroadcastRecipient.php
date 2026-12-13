<?php

namespace App\Models;

use App\Enums\Delivery\BroadcastRecipientStatus;
use Carbon\CarbonImmutable;
use Database\Factories\BroadcastRecipientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $broadcast_id
 * @property int $user_id
 * @property BroadcastRecipientStatus $status
 * @property int|null $message_id
 * @property CarbonImmutable|null $attempted_at
 * @property-read Broadcast|null $broadcast
 * @property-read User|null $user
 */
class BroadcastRecipient extends Model
{
    /** @use HasFactory<BroadcastRecipientFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = ['broadcast_id', 'user_id', 'status', 'message_id', 'attempted_at'];

    protected $attributes = ['status' => BroadcastRecipientStatus::Pending->value];

    /** @return BelongsTo<Broadcast, $this> */
    public function broadcast(): BelongsTo
    {
        return $this->belongsTo(Broadcast::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['status' => BroadcastRecipientStatus::class, 'message_id' => 'integer', 'attempted_at' => 'immutable_datetime'];
    }
}
