<?php

namespace App\Services\Owner;

use App\Enums\MediaVisibility;
use App\Jobs\Owner\DeleteOwnerPhotoFiles;
use App\Models\MediaFile;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToReadFile;

/**
 * The originals of the owner photos on the private disk (WP-84, "Photos"; SEC-REQ-016). Identical uploads share one
 * original (`originals/{sha256}.{ext}`, `HashedUploader`), with the media module's private files too, so an
 * `owner_listing_photos` row is a reference, not the object. An original is deleted only when no owner photo and no
 * `media_files` row names its key, checked under a lock on the key (a PostgreSQL advisory lock for the transaction;
 * SQLite runs one writer) after the commit that deleted the reference; an upload takes the same lock before it records
 * its reference and stores the object again if a deletion took it meanwhile. The media module keeps the same rule for
 * its private files: `MediaFile::recordFor()` takes the lock before it records a private file, and a deletion of a
 * media file's objects takes it and keeps an original an owner photo names (`namedByOwnerPhoto()`).
 */
final class OwnerOriginals
{
    /**
     * Reads the current cover from the private disk, including while the listing is held.
     *
     * @throws UnableToReadFile When a cover row names an unreadable original.
     */
    public function cover(OwnerListing $listing): ?string
    {
        $cover = $listing->photos()->where('position', 1)->first();

        if ($cover === null) {
            return null;
        }

        return Storage::disk(MediaVisibility::Private->disk())->get($cover->original_path)
            ?? throw UnableToReadFile::fromLocation($cover->original_path);
    }

    /** Takes the lock of `$key` until the current transaction ends. */
    public function lock(string $key): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 84))', ['owner-original:'.$key]);
        }
    }

    /** Whether an owner photo or a private media file names the key. */
    public function referenced(string $key): bool
    {
        return OwnerListingPhoto::query()->where('original_path', $key)->exists()
            || MediaFile::query()->where('disk', MediaVisibility::Private->disk())->where('key', $key)->exists();
    }

    /** Whether an owner photo names the object: only a private original can be one. */
    public function namedByOwnerPhoto(string $disk, string $key): bool
    {
        return $disk === MediaVisibility::Private->disk() && OwnerListingPhoto::query()->where('original_path', $key)->exists();
    }

    /**
     * After the commit, deletes each original that no reference names any more.
     *
     * @param  array<int, string|null>  $keys
     */
    public function releaseLater(array $keys): void
    {
        $keys = array_values(array_unique(array_filter($keys, is_string(...))));

        if ($keys === []) {
            return;
        }

        DB::afterCommit(function () use ($keys): void {
            foreach ($keys as $key) {
                if (! $this->release($key)) {
                    Log::error('owner.photos.delete_failed', ['files' => 'original']);
                    dispatch(DeleteOwnerPhotoFiles::original($key));
                }
            }
        });
    }

    /** Deletes an original no reference names any more; false when the storage did not (the disks do not throw). */
    public function release(string $key): bool
    {
        return DB::transaction(function () use ($key): bool {
            $this->lock($key);

            return $this->referenced($key)
                || rescue(fn (): bool => Storage::disk(MediaVisibility::Private->disk())->delete($key), false, false);
        });
    }
}
