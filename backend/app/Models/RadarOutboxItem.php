<?php

namespace App\Models;

use App\Enums\Delivery\OutboxKind;
use Carbon\CarbonImmutable;
use Database\Factories\RadarOutboxItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A row of the radar outbox (WP-46): written by `App\Services\Delivery\DeliveryPlanner` and
 * `App\Services\Delivery\DatabaseRadarOutbox`, one per user and listing. The sender sees it as the readonly
 * `App\Services\Delivery\OutboxItem`.
 *
 * @property int $id
 * @property int $user_id
 * @property string|null $radar_id
 * @property int $listing_number
 * @property string|null $source_channel
 * @property int|null $source_post_id
 * @property OutboxKind $kind
 * @property CarbonImmutable $matched_at
 * @property CarbonImmutable $release_at
 * @property CarbonImmutable|null $claimed_at
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $failed_at
 * @property string|null $fail_reason
 * @property int $attempts
 * @property-read User $user
 */
class RadarOutboxItem extends Model
{
    /** @use HasFactory<RadarOutboxItemFactory> */
    use HasFactory;

    protected $table = 'radar_outbox';

    public $timestamps = false;

    /** No `user_id`: the planner inserts its rows with the user explicitly. */
    protected $fillable = [
        'radar_id', 'listing_number', 'source_channel', 'source_post_id', 'kind', 'matched_at', 'release_at', 'claimed_at',
        'sent_at', 'failed_at', 'fail_reason', 'attempts',
    ];

    /**
     * The column default, so a new instance reads as the row it becomes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'attempts' => 0,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'listing_number' => 'integer',
            'source_post_id' => 'integer',
            'kind' => OutboxKind::class,
            'matched_at' => 'datetime',
            'release_at' => 'datetime',
            'claimed_at' => 'datetime',
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
            'attempts' => 'integer',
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
