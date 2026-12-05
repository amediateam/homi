<?php

namespace App\Models;

use App\Enums\Telegram\StartPayloadKind;
use Carbon\CarbonImmutable;
use Database\Factories\UserAttributionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One `/start` of a user that carried a storable payload (WP-52, BR-BOT-096): written only by
 * `App\Services\Telegram\AttributionRecorder`. The earliest row is the first touch, the latest the last.
 *
 * @property int $id
 * @property int $user_id
 * @property StartPayloadKind $kind
 * @property string $raw_payload
 * @property string|null $source
 * @property string|null $tag
 * @property string|null $seo_lang
 * @property string|null $seo_slice
 * @property string|null $visit_id
 * @property int|null $listing_number
 * @property string|null $source_channel
 * @property int|null $source_post_id
 * @property CarbonImmutable $touched_at
 * @property-read User $user
 */
class UserAttribution extends Model
{
    /** @use HasFactory<UserAttributionFactory> */
    use HasFactory;

    public $timestamps = false;

    /** No `user_id`: a row gets its owner only through the user's relation or an explicit insert. */
    protected $fillable = [
        'kind', 'raw_payload', 'source', 'tag', 'seo_lang', 'seo_slice', 'visit_id', 'listing_number', 'source_channel',
        'source_post_id', 'touched_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'kind' => StartPayloadKind::class,
            'listing_number' => 'integer',
            'source_post_id' => 'integer',
            'touched_at' => 'datetime',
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
