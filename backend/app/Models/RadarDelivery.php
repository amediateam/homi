<?php

namespace App\Models;

use App\Enums\Delivery\DeliveryOrigin;
use Carbon\CarbonImmutable;
use Database\Factories\RadarDeliveryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A listing a radar sent, or is sending, to a user's chat (WP-46): written only by
 * `App\Services\Delivery\DeliveryLedger`, one row per user and listing. `first_radar_id` names the radar of that
 * delivery, `chat_id` and `message_id` the message once it exists; a starter's claim holds the chat alone while its
 * list is being sent.
 *
 * @property int $id
 * @property int $user_id
 * @property int $listing_number
 * @property string|null $source_channel
 * @property int|null $source_post_id
 * @property string|null $first_radar_id
 * @property DeliveryOrigin $origin
 * @property int|null $chat_id
 * @property int|null $message_id
 * @property CarbonImmutable $delivered_at
 * @property-read User $user
 */
class RadarDelivery extends Model
{
    /** @use HasFactory<RadarDeliveryFactory> */
    use HasFactory;

    public $timestamps = false;

    /** No `user_id`: the ledger inserts its rows with the user explicitly. */
    protected $fillable = ['listing_number', 'source_channel', 'source_post_id', 'first_radar_id', 'origin', 'chat_id', 'message_id', 'delivered_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'listing_number' => 'integer',
            'source_post_id' => 'integer',
            'origin' => DeliveryOrigin::class,
            'chat_id' => 'integer',
            'message_id' => 'integer',
            'delivered_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
