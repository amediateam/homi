<?php

namespace App\Services\Owner;

use App\Enums\MediaVisibility;
use App\Jobs\Owner\DeleteOwnerPhotoFiles;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use App\Services\Telegram\Metrics\BotMetrics;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Exceptions\ImageException;
use Intervention\Image\ImageManager;
use League\Flysystem\FilesystemException;
use Throwable;

/**
 * The public copies of a published owner listing's photos (WP-84, "Photos"): `owner/<token>/<n>.jpg` (JPEG, long side
 * at most 2 048 px) and `owner/<token>/<n>.s.jpg` (480 px) on the public disk, `<n>` the position from 1, addressed as
 * `<MEDIA_PUBLIC_URL>/owner/<token>/<n>.jpg?v=<version>` — the `…/<digits>/<digits>.jpg?…` form from which the Mini App
 * derives the small variant. `<token>` is 20 random digits, new for every version of the copies, so no path holds the
 * listing number and the CDN, which ignores query strings, serves a new path for every change. The new token is
 * stored after its copies exist, then the previous token's copies are deleted. No cache header is stored with a copy:
 * the CDN vhost gives every key outside `originals/` and `derived/` one hour, so a deleted copy is gone from the edge
 * within the hour (docs/infrastructure/cdn.md). A listing that may not show photos
 * (held, withdrawn, let, removed, or never published) has none.
 */
final class PublicPhotoWriter
{
    private const int LARGE = 2048;

    private const int SMALL = 480;

    public function __construct(private readonly ImageManager $images) {}

    /** The cover for a moderation notice, with a 1280 px maximum and no source metadata. */
    public function moderationCover(OwnerListing $listing): ?string
    {
        try {
            $bytes = app(OwnerOriginals::class)->cover($listing);

            return $bytes === null ? null
                : (string) $this->images->decodeBinary($bytes)->scaleDown(1280, 1280)->encode(new JpegEncoder(quality: 85, strip: true));
        } catch (FilesystemException|ImageException) {
            app(BotMetrics::class)->increment('moderation_cover_failed_total');

            return null;
        }
    }

    /**
     * Writes the copies of a listing that may show photos under a new token, else deletes them. One run per listing at a
     * time (a cache lock): the copies are written first, then the token is stored under the row's lock only if the
     * listing still shows photos, else the new copies go; a failure while writing deletes what was written. So no run,
     * however it interleaves with another, a hold, a removal or an erasure, leaves copies under a token no row names.
     */
    public function sync(OwnerListing $listing): void
    {
        $id = $listing->id;

        Cache::lock('owner-public-photos:'.$id, 300)->block(60, function () use ($id): void {
            $listing = OwnerListing::query()->find($id);

            if ($listing === null) {
                return;
            }

            if (! $listing->showsPhotos()) {
                $this->delete($listing);

                return;
            }

            $token = self::token();
            $photos = $listing->photos()->get();

            try {
                $this->write($photos, $token);
            } catch (Throwable $e) {
                self::deleteToken($token);

                throw $e;
            }

            $set = self::signature($photos);
            $previous = PersonalWrites::run(fn (): string|false|null => DB::transaction(function () use ($id, $token, $set): string|false|null {
                $locked = OwnerListing::query()->whereKey($id)->lockForUpdate()->first();

                if ($locked === null || ! $locked->showsPhotos()) {
                    return false;
                }

                $previous = $locked->photo_token;
                $locked->forceFill(['photo_token' => $token, 'photo_set' => $set])->save();

                return $previous;
            }));

            if ($previous === false) {
                // The listing left while its copies were written. The run its leaving asked for may have been dropped as
                // a double of this one, so the copies the row still names go here too.
                self::deleteToken($token);
                $this->delete($listing);
            } elseif ($previous !== null && $previous !== $token) {
                self::deleteToken($previous);
            }
        });
    }

    /** Deletes the copies of a listing that does not show photos, and forgets their token, under the row's lock. */
    public function delete(OwnerListing $listing): void
    {
        $previous = PersonalWrites::run(fn (): ?string => DB::transaction(function () use ($listing): ?string {
            $locked = OwnerListing::query()->whereKey($listing->getKey())->lockForUpdate()->first();

            if ($locked === null || $locked->photo_token === null || $locked->showsPhotos()) {
                return null;
            }

            $token = $locked->photo_token;
            $locked->forceFill(['photo_token' => null, 'photo_set' => null])->save();

            return $token;
        }));

        if ($previous !== null) {
            self::deleteToken($previous);
        }
    }

    /**
     * The large and the small copy of every photo under `owner/<token>/`; an original that is gone is logged with the
     * photo's id and skipped.
     *
     * @param  iterable<OwnerListingPhoto>  $photos
     */
    private function write(iterable $photos, string $token): void
    {
        $public = Storage::disk(MediaVisibility::Public->disk());
        $private = Storage::disk(MediaVisibility::Private->disk());

        foreach ($photos as $photo) {
            $bytes = $private->get($photo->original_path);

            if ($bytes === null) {
                Log::warning('An owner photo has no original; its public copies are skipped.', ['photo' => $photo->id]);

                continue;
            }

            $large = $this->images->decodeBinary($bytes)->scaleDown(self::LARGE, self::LARGE);
            $public->put("owner/{$token}/{$photo->position}.jpg", (string) $large->encode(new JpegEncoder(quality: 85)), ['visibility' => 'public', 'ContentType' => 'image/jpeg']);
            $public->put("owner/{$token}/{$photo->position}.s.jpg", (string) $large->scaleDown(self::SMALL, self::SMALL)->encode(new JpegEncoder(quality: 85)), ['visibility' => 'public', 'ContentType' => 'image/jpeg']);
        }
    }

    /**
     * The photos a set of copies shows, in their order: ids, positions and versions. The owner's view names the public
     * copies only while it equals `photo_set`, so an answer never points at copies of another order or set.
     *
     * @param  iterable<OwnerListingPhoto>  $photos
     */
    public static function signature(iterable $photos): string
    {
        $parts = [];

        foreach ($photos as $photo) {
            $parts[] = $photo->id.':'.$photo->position.':'.$photo->version;
        }

        return hash('sha256', implode('|', $parts));
    }

    /**
     * Deletes the copies of one token (the listing row may be gone already). No row names them any more, so a deletion
     * the storage refuses is logged and tried again by `DeleteOwnerPhotoFiles`.
     */
    public static function deleteToken(string $token): void
    {
        if (! self::erase($token)) {
            Log::error('owner.photos.delete_failed', ['files' => 'public copies']);
            dispatch(DeleteOwnerPhotoFiles::copies($token));
        }
    }

    /** One attempt to delete the copies of a token; false when the storage did not (the disks do not throw). */
    public static function erase(string $token): bool
    {
        return rescue(fn (): bool => Storage::disk(MediaVisibility::Public->disk())->deleteDirectory("owner/{$token}"), false, false);
    }

    /** @return list<string> the tokens that have copies on the public disk, whether a listing names them or not */
    public static function tokens(): array
    {
        $names = array_map(basename(...), Storage::disk(MediaVisibility::Public->disk())->directories('owner'));

        return array_values(array_filter($names, static fn (string $name): bool => preg_match('/^\d{20}$/D', $name) === 1));
    }

    /** Whether a copy of the token was written at or after the moment. */
    public static function writtenSince(string $token, CarbonInterface $moment): bool
    {
        $disk = Storage::disk(MediaVisibility::Public->disk());

        return array_any($disk->allFiles("owner/{$token}"), static fn (string $file): bool => $disk->lastModified($file) >= $moment->getTimestamp());
    }

    /** The public address of a photo's large copy under the listing's current token. */
    public static function url(string $token, OwnerListingPhoto $photo): string
    {
        $key = "owner/{$token}/{$photo->position}.jpg";
        $base = Config::string('media.public_url');
        $address = $base !== '' ? $base.'/'.$key : Storage::disk(MediaVisibility::Public->disk())->url($key);

        return $address.'?v='.$photo->version;
    }

    /** 20 random decimal digits: two parts of ten. */
    private static function token(): string
    {
        return sprintf('%010d%010d', random_int(0, 9_999_999_999), random_int(0, 9_999_999_999));
    }
}
