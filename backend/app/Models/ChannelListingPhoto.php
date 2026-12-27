<?php

namespace App\Models;

use App\Enums\ChannelPhotoStatus;
use Carbon\CarbonImmutable;
use Database\Factories\ChannelListingPhotoFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A photo of a channel listing (WP-103). HOMI shows only its own copy: `path` on the public disk, once `ready` (WP-104
 * fetches them); `source_url` is the collector's address and is never sent to a client.
 *
 * @property string $id
 * @property string $channel_listing_id
 * @property int $position
 * @property string $source_key
 * @property string $source_url
 * @property ChannelPhotoStatus $status
 * @property string|null $path
 * @property string|null $fingerprint 16 hex digits
 * @property CarbonImmutable|null $fetched_at
 */
class ChannelListingPhoto extends Model
{
    /** @use HasFactory<ChannelListingPhotoFactory> */
    use HasFactory, HasUlids;

    protected $fillable = ['channel_listing_id', 'position', 'source_key', 'source_url', 'status', 'path', 'fingerprint', 'fetched_at'];

    /** @var list<string> */
    protected $hidden = ['source_url'];

    /** @return BelongsTo<ChannelListing, $this> */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(ChannelListing::class, 'channel_listing_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['position' => 'integer', 'status' => ChannelPhotoStatus::class, 'fetched_at' => 'immutable_datetime'];
    }
}
