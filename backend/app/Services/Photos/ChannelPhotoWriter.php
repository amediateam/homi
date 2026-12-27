<?php

namespace App\Services\Photos;

use App\Enums\ChannelPhotoStatus;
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

    public function write(#[\SensitiveParameter] ChannelListingPhoto $photo, #[\SensitiveParameter] string $bytes): void
    {
        if (hash('sha256', $photo->source_url) !== $photo->source_key && hash('sha256', $bytes) !== $photo->source_key) {
            throw new PhotoFailure('hash_mismatch');
        }

        $image = $this->decode($bytes)->scaleDown(1600, 1600);
        $encoder = new JpegEncoder(quality: 85, strip: true);
        $large = (string) $image->encode($encoder);
        $hash = hash('sha256', $large);
        $directory = 'channel/'.substr($hash, 0, 2);
        $path = "{$directory}/{$hash}.jpg";
        // Persist this with the ready update once channel_listing_photos has a dHash column.
        $this->fingerprint->hash($image);
        $small = (string) $image->scaleDown(480, 480)->encode($encoder);

        // The sweep must not remove an old, unreferenced copy while a new row adopts it.
        Cache::lock("photos:files:{$directory}", 120)->block(30, function () use ($photo, $path, $large, $small): void {
            $disk = Storage::disk('public');
            foreach ([$path => $large, self::smallPath($path) => $small] as $file => $jpeg) {
                if (! $disk->exists($file) && ! $disk->put($file, $jpeg, ['visibility' => 'public', 'ContentType' => 'image/jpeg'])) {
                    throw new PhotoFailure('storage');
                }
            }

            self::pending($photo->id)->where('source_key', $photo->source_key)->update([
                'status' => ChannelPhotoStatus::Ready, 'path' => $path, 'fetched_at' => now(),
            ]);
        });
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
        if (max($width, $height) > Config::integer('media.max_dimension') || $width * $height > Config::integer('media.max_pixels')) {
            throw new PhotoFailure('canvas_too_large');
        }
    }
}
