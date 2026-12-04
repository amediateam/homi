<?php

namespace App\Services\Owner;

use App\Enums\MediaVisibility;
use App\Exceptions\Owner\OwnerListingLocked;
use App\Exceptions\Owner\OwnerPhotoLimit;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Services\Media\HashedUploader;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The photos of an owner listing (WP-84, "Photos"). An upload goes through `HashedUploader` (JPEG, PNG and WebP only;
 * the declared canvas checked before decoding; orientation applied and every metadata block dropped on re-encoding)
 * into the private disk, and becomes the last position; `limits.photos` (10) refuses the next one. Delete and order
 * renumber the positions from 1, the first being the cover. A row is a reference: its original goes with its last
 * reference (`OwnerOriginals`). Every change of a published listing writes its public copies again; a change of an
 * `active` listing raises `OwnerListingEdited` (`photos`), of one its owner paused adds `photos` to `paused_edits`.
 */
final class OwnerPhotoService
{
    /** The types the cabinet takes: GIF is refused (WP-84). */
    public const array MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        private readonly HashedUploader $uploader,
        private readonly OwnerOriginals $originals,
        private readonly OwnerListingChanges $changes,
    ) {}

    public function store(OwnerListing $listing, UploadedFile $file): OwnerListing
    {
        $this->assertCanAdd($listing);
        $stored = $this->uploader->storeUploadedFile($file, MediaVisibility::Private, self::MIMES);

        try {
            return PersonalWrites::run(fn (): OwnerListing => DB::transaction(function () use ($listing, $stored): OwnerListing {
                $locked = $this->lockListing($listing);
                $this->assertCanAdd($locked);
                $this->originals->lock($stored->key);
                $this->uploader->ensureStored($stored, MediaVisibility::Private);

                $photo = new OwnerListingPhoto([
                    'position' => (int) $locked->photos()->max('position') + 1,
                    'original_path' => $stored->key,
                    'version' => substr($stored->sha256, 0, 8),
                ]);
                $photo->listing()->associate($locked);
                $photo->save();
                $this->changes->changed($locked, 'photos');
                $locked->touch();

                return $locked;
            }));
        } catch (Throwable $e) {
            $this->originals->releaseLater([$stored->key]);

            throw $e;
        }
    }

    public function destroy(OwnerListing $listing, string $photoId): OwnerListing
    {
        return PersonalWrites::run(fn (): OwnerListing => DB::transaction(function () use ($listing, $photoId): OwnerListing {
            $locked = $this->lockListing($listing);
            $this->assertUnlocked($locked);
            $photo = $locked->photos()->whereKey($photoId)->firstOrFail();
            $photo->delete();
            $this->renumber($locked, self::photoIds($locked));
            $this->originals->releaseLater([$photo->original_path]);
            $this->changes->changed($locked, 'photos');
            $locked->touch();

            return $locked;
        }));
    }

    /** @param  list<string>  $ids  every photo of the listing, in the new order */
    public function order(OwnerListing $listing, array $ids): OwnerListing
    {
        return PersonalWrites::run(fn (): OwnerListing => DB::transaction(function () use ($listing, $ids): OwnerListing {
            $locked = $this->lockListing($listing);
            $this->assertUnlocked($locked);
            $current = self::photoIds($locked);

            if (count($ids) !== count($current) || array_diff($ids, $current) !== [] || count(array_unique($ids)) !== count($ids)) {
                throw ValidationException::withMessages(['ids' => 'The order must name every photo of the listing once.']);
            }

            if ($ids !== $current) {
                $this->renumber($locked, $ids);
                $this->changes->changed($locked, 'photos');
                $locked->touch();
            }

            return $locked;
        }));
    }

    /**
     * Deletes every photo reference of the listing inside the caller's transaction; after the commit, the originals no
     * one else names and the public copies (destroy, erasure). The token is read under the row's lock: a run of
     * `PublicPhotoWriter::sync()` that stored a new one first is seen, one that comes after finds no row and deletes
     * its own copies.
     */
    public function forget(OwnerListing $listing): void
    {
        $keys = $listing->photos()->pluck('original_path')->all();
        $listing->photos()->delete();
        $this->originals->releaseLater($keys);
        $token = OwnerListing::query()->whereKey($listing->getKey())->lockForUpdate()->value('photo_token');

        if ($token !== null) {
            DB::afterCommit(fn () => PublicPhotoWriter::deleteToken($token));
        }
    }

    /** @return list<string> the ids of the listing's photos in their order */
    private static function photoIds(OwnerListing $listing): array
    {
        return array_values($listing->photos()->get()->map(fn (OwnerListingPhoto $photo): string => $photo->id)->all());
    }

    private function lockListing(OwnerListing $listing): OwnerListing
    {
        return OwnerListing::query()->whereKey($listing->getKey())->lockForUpdate()->firstOrFail();
    }

    private function assertUnlocked(OwnerListing $listing): void
    {
        if ($listing->locked()) {
            throw new OwnerListingLocked;
        }
    }

    private function assertCanAdd(OwnerListing $listing): void
    {
        $this->assertUnlocked($listing);

        if ($listing->photos()->count() >= Config::integer('owner.limits.photos')) {
            throw new OwnerPhotoLimit;
        }
    }

    /**
     * Positions 1 … n in the order of `$ids`, in two passes so that the unique (listing, position) never sees two rows
     * at one position.
     *
     * @param  list<string>  $ids
     */
    private function renumber(OwnerListing $listing, array $ids): void
    {
        $listing->photos()->update(['position' => DB::raw('position + 1000')]);

        foreach ($ids as $index => $id) {
            OwnerListingPhoto::query()->whereKey($id)->update(['position' => $index + 1]);
        }
    }
}
