<?php

namespace App\Services\Photos;

use App\Enums\ChannelPhotoStatus;
use App\Enums\MediaVisibility;
use App\Models\ChannelListingPhoto;
use finfo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Exceptions\ImageException;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;

final class ChannelPhotoWriter
{
    public function __construct(private readonly ImageManager $images, private readonly PhotoFingerprint $fingerprint) {}

    /** @return Builder<ChannelListingPhoto> */
    public static function pending(string $id): Builder
    {
        return ChannelListingPhoto::query()->whereKey($id)->where('status', ChannelPhotoStatus::Pending)
            ->whereRelation('listing', 'purged_at', null);
    }

    /** Whether the photo still waited and now has its copy. */
    public function write(#[\SensitiveParameter] ChannelListingPhoto $photo, #[\SensitiveParameter] string $bytes): bool
    {
        if (hash('sha256', $photo->source_url) !== $photo->source_key && hash('sha256', $bytes) !== $photo->source_key) {
            throw new PhotoFailure('hash_mismatch');
        }

        $image = $this->decode($bytes)->scaleDown(1600, 1600);
        $encoder = new JpegEncoder(quality: 85, strip: true);
        $large = (string) $image->encode($encoder);
        $name = self::digits(hash('sha256', $large, true));
        $directory = 'channel/'.substr($name, 0, 3);
        $path = "{$directory}/{$name}.jpg";
        $fingerprint = $this->fingerprint->hash($image);
        $small = (string) $image->scaleDown(480, 480)->encode($encoder);

        // The sweep must not remove an old, unreferenced copy while a new row adopts it.
        return Cache::lock("photos:files:{$directory}", 120)->block(30, function () use ($photo, $path, $large, $small, $fingerprint): bool {
            $disk = Storage::disk(MediaVisibility::Public->disk());
            foreach ([$path => $large, self::smallPath($path) => $small] as $file => $jpeg) {
                if (! $disk->exists($file) && ! $disk->put($file, $jpeg, ['visibility' => 'public', 'ContentType' => 'image/jpeg'])) {
                    throw new PhotoFailure('storage', true);
                }
            }

            return self::pending($photo->id)->where('source_key', $photo->source_key)->update([
                'status' => ChannelPhotoStatus::Ready, 'path' => $path, 'fingerprint' => $fingerprint, 'fetched_at' => now(),
            ]) > 0;
        });
    }

    /** Three decimal digits per byte: the Mini App derives the small copy only of `…/<digits>/<digits>.jpg?…`. */
    private static function digits(string $hash): string
    {
        return implode('', array_map(static fn (string $byte): string => sprintf('%03d', ord($byte)), str_split($hash)));
    }

    public static function smallPath(string $path): string
    {
        return substr($path, 0, -4).'.s.jpg';
    }

    private function decode(#[\SensitiveParameter] string $bytes): ImageInterface
    {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)
            || ! isset(Config::array('media.allowed_mimes')[$mime])) {
            throw new PhotoFailure('unsupported_type');
        }

        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size[0] < 1 || $size[1] < 1 || $size['mime'] !== $mime) {
            throw new PhotoFailure('invalid_image');
        }

        $this->checkCanvas($size[0], $size[1]);
        try {
            $image = $this->images->decodeBinary($bytes)->orient();
        } catch (ImageException) {
            throw new PhotoFailure('invalid_image');
        }
        $this->checkCanvas($image->width(), $image->height());

        return $image;
    }

    private function checkCanvas(int $width, int $height): void
    {
        if (max($width, $height) > Config::integer('media.max_dimension') || $width * $height > Config::integer('photos.max_pixels')) {
            throw new PhotoFailure('canvas_too_large');
        }
    }
}
