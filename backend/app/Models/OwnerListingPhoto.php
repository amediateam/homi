<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\OwnerListingPhotoFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A photo of an owner listing (WP-84, "Photos"): a reference to an original on the private disk, which identical
 * uploads share (`original_path`); `OwnerPhotoService` deletes the original with its last reference. `position` 1 is
 * the cover; `version` the first 8 hex of the original's SHA-256.
 *
 * @property string $id
 * @property string $owner_listing_id
 * @property int $position
 * @property string $original_path
 * @property string $version
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class OwnerListingPhoto extends Model
{
    /** @use HasFactory<OwnerListingPhotoFactory> */
    use HasFactory, HasUlids;

    protected $fillable = ['position', 'original_path', 'version'];

    public function newUniqueId(): string
    {
        return (string) Str::ulid();
    }

    /** @return BelongsTo<OwnerListing, $this> */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(OwnerListing::class, 'owner_listing_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['position' => 'integer'];
    }
}
