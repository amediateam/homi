<?php

namespace App\Models;

use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use Carbon\CarbonImmutable;
use Database\Factories\BotListingMessageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One listing card the bot sent (WP-53, "The delivered-card log"): written only by `App\Services\Delivery\CardSender`,
 * ids only. No seeder: a log table has no seed data.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $chat_id
 * @property int|null $message_id
 * @property int $listing_number
 * @property string|null $source_channel
 * @property int|null $source_post_id
 * @property string|null $radar_id
 * @property CardOrigin $origin
 * @property bool $is_photo
 * @property bool $is_rich a rich message (WP-66); `is_photo` is false then
 * @property CardMessageState $state
 * @property CarbonImmutable $sent_at
 * @property CarbonImmutable|null $edited_at
 * @property-read User $user
 * @property-read Radar|null $radar
 */
class BotListingMessage extends Model
{
    /** @use HasFactory<BotListingMessageFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'user_id', 'chat_id', 'message_id', 'listing_number', 'source_channel', 'source_post_id', 'radar_id', 'origin',
        'is_photo', 'is_rich', 'state', 'sent_at', 'edited_at',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['state' => 'sent', 'is_rich' => false];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'chat_id' => 'integer',
            'message_id' => 'integer',
            'listing_number' => 'integer',
            'source_post_id' => 'integer',
            'origin' => CardOrigin::class,
            'is_photo' => 'boolean',
            'is_rich' => 'boolean',
            'state' => CardMessageState::class,
            'sent_at' => 'datetime',
            'edited_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Radar, $this>
     */
    public function radar(): BelongsTo
    {
        return $this->belongsTo(Radar::class);
    }
}
