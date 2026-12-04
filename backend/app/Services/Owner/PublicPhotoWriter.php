<?php

namespace App\Services\Owner;

use App\Enums\MediaVisibility;
use App\Models\OwnerListing;
use App\Models\OwnerListingPhoto;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\ImageManager;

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

    /** Writes the copies of a listing that may show photos under a new token, else deletes them. */
    public function sync(OwnerListing $listing): void
    {
        if (! $listing->showsPhotos()) {
            $this->delete($listing);

            return;
        }

        $token = self::token();
        $public = Storage::disk(MediaVisibility::Public->disk());
        $private = Storage::disk(MediaVisibility::Private->disk());

        foreach ($listing->photos()->get() as $photo) {
            $bytes = $private->get($photo->original_path);

            if ($bytes === null) {
                continue;
            }

            foreach ([self::LARGE => '.jpg', self::SMALL => '.s.jpg'] as $side => $suffix) {
                $copy = (string) $this->images->decodeBinary($bytes)->scaleDown($side, $side)->encode(new JpegEncoder(quality: 85));
                $public->put("owner/{$token}/{$photo->position}{$suffix}", $copy, ['visibility' => 'public', 'ContentType' => 'image/jpeg']);
            }
        }

        $previous = $listing->photo_token;
        PersonalWrites::run(fn () => $listing->forceFill(['photo_token' => $token])->save());

        if ($previous !== null && $previous !== $token) {
            $public->deleteDirectory("owner/{$previous}");
        }
    }

    /** Deletes the copies at once and forgets their token. */
    public function delete(OwnerListing $listing): void
    {
        $previous = $listing->photo_token;

        if ($previous === null) {
            return;
        }

        PersonalWrites::run(fn () => $listing->forceFill(['photo_token' => null])->save());
        self::deleteToken($previous);
    }

    /** Deletes the copies of one token (the listing row may be gone already). */
    public static function deleteToken(string $token): void
    {
        Storage::disk(MediaVisibility::Public->disk())->deleteDirectory("owner/{$token}");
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
