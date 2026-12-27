<?php

namespace App\Models;

use App\Casts\GeoPointCast;
use App\Enums\ChannelListingStatus;
use App\Enums\Currency;
use App\Enums\Deal;
use App\Enums\PropertyType;
use App\Services\Sources\Data\GeoPoint;
use Carbon\CarbonImmutable;
use Database\Factories\ChannelListingFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A listing of a Telegram channel (WP-103), written only by the intake. `text` and `phone` hold the author's number:
 * both are ciphertext in the table and stay out of `toArray()`. `price` is in whole units of `currency` — for a month, a
 * day or the whole flat, as `deal` says —, `price_usd` in whole dollars.
 *
 * @property string $id
 * @property int $number
 * @property string $source_listing_id
 * @property int $source_channel_id
 * @property int|null $post_id `null` once purged
 * @property int $segment_index
 * @property string|null $post_url
 * @property int $source_version
 * @property ChannelListingStatus $status
 * @property string|null $merged_into_id
 * @property string|null $duplicate_group
 * @property Deal $deal
 * @property PropertyType $type
 * @property string $city
 * @property string|null $district_code
 * @property string|null $landmark
 * @property GeoPoint|null $location
 * @property int|null $rooms
 * @property int|null $floor
 * @property int|null $floors_total
 * @property string|null $area_m2
 * @property string|null $land_sotka
 * @property int|null $price
 * @property Currency|null $currency
 * @property int|null $price_usd
 * @property bool $negotiable
 * @property string|null $renovation
 * @property bool|null $furniture
 * @property bool|null $pets
 * @property list<array{at: string, price_usd: int}> $price_history oldest first, one entry per change
 * @property string|null $text
 * @property string|null $language
 * @property string|null $phone E.164
 * @property string|null $contact_username
 * @property string|null $author_key
 * @property string $author_role `owner`, `agent`, `agency` or `unknown`
 * @property bool $has_video
 * @property CarbonImmutable $posted_at
 * @property CarbonImmutable|null $left_feed_at
 * @property CarbonImmutable|null $purged_at
 * @property CarbonImmutable|null $removed_at when the author or the channel had it removed (WP-112)
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read SourceChannel $channel
 */
class ChannelListing extends Model
{
    /** @use HasFactory<ChannelListingFactory> */
    use HasFactory, HasUlids;

    protected $guarded = ['id'];

    /** @var list<string> */
    protected $hidden = ['text', 'phone', 'author_key'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'active', 'price_history' => '[]', 'author_role' => 'unknown'];

    /** @return BelongsTo<SourceChannel, $this> */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(SourceChannel::class, 'source_channel_id');
    }

    /** @return BelongsTo<SourceListing, $this> */
    public function sourceListing(): BelongsTo
    {
        return $this->belongsTo(SourceListing::class);
    }

    /** @return HasMany<ChannelListingPhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(ChannelListingPhoto::class)->orderBy('position');
    }

    /** Whether the listing is in the feed. `whereListed()` is the same rule as a query. */
    public function listed(): bool
    {
        return $this->status === ChannelListingStatus::Active && $this->merged_into_id === null;
    }

    /** @param  Builder<self>  $query */
    public function scopeWhereListed(Builder $query): void
    {
        $query->where('status', ChannelListingStatus::Active->value)->whereNull('merged_into_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'post_id' => 'integer',
            'segment_index' => 'integer',
            'source_version' => 'integer',
            'status' => ChannelListingStatus::class,
            'deal' => Deal::class,
            'type' => PropertyType::class,
            'location' => GeoPointCast::class,
            'rooms' => 'integer',
            'floor' => 'integer',
            'floors_total' => 'integer',
            'area_m2' => 'decimal:1',
            'land_sotka' => 'decimal:2',
            'price' => 'integer',
            'currency' => Currency::class,
            'price_usd' => 'integer',
            'negotiable' => 'boolean',
            'furniture' => 'boolean',
            'pets' => 'boolean',
            'price_history' => 'array',
            'text' => 'encrypted',
            'phone' => 'encrypted',
            'has_video' => 'boolean',
            'posted_at' => 'immutable_datetime',
            'left_feed_at' => 'immutable_datetime',
            'purged_at' => 'immutable_datetime',
            'removed_at' => 'immutable_datetime',
        ];
    }
}
