<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\OwnerListingOpenFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The opens of an owner listing's card on one day in Asia/Tashkent (WP-84): the source of `stats.daily`. Written by
 * `ViewRecorder` (part B of WP-84); a composite key, so rows are written with `upsert()`, never saved one by one.
 *
 * @property string $owner_listing_id
 * @property CarbonImmutable $day
 * @property int $opens
 */
class OwnerListingOpen extends Model
{
    /** @use HasFactory<OwnerListingOpenFactory> */
    use HasFactory;

    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'owner_listing_id';

    protected $keyType = 'string';

    protected $fillable = ['owner_listing_id', 'day', 'opens'];

    /** @return BelongsTo<OwnerListing, $this> */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(OwnerListing::class, 'owner_listing_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['day' => 'immutable_date', 'opens' => 'integer'];
    }
}
