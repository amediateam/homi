<?php

namespace App\Services\Media;

use App\Enums\MediaVisibility;
use App\Exceptions\MediaException;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Encoders\GifEncoder;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\PngEncoder;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\Exceptions\RuntimeException as ImageException;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\EncodedImageInterface;
use Intervention\Image\Interfaces\ImageInterface;

/**
 * Validate → normalise → store an original image under `originals/{sha256}.{ext}`.
 *
 * Ported from app.uz `Services/Media/HashedUploader` (catalogue A6): the MIME type is sniffed
 * from the bytes, the image is decoded and re-encoded (orientation applied, EXIF/metadata
 * dropped) and the key is the SHA-256 of the stored bytes, so identical uploads share one object.
 *
 * Before decoding, the declared canvas is read from the header (`getimagesizefromstring()`): an unreadable header is
 * `undecodable`, a side above `media.max_dimension` or more than `media.max_pixels` pixels `too_big`, so a small file
 * declaring a huge canvas is refused without decoding it (WP-84, SEC-REQ-023). A caller may narrow the accepted types
 * (`$mimes`, a subset of `media.allowed_mimes`): the owner cabinet refuses GIF.
 */
final class HashedUploader
{
    public function __construct(private readonly ImageManager $images) {}

    /** @param  list<string>|null  $mimes  the accepted types, a subset of `media.allowed_mimes`; null = all of them */
    public function storeUploadedFile(UploadedFile $file, MediaVisibility $visibility, ?array $mimes = null): StoredOriginal
    {
        return $this->storeBytes((string) $file->get(), $visibility, $mimes);
    }

    /** @param  list<string>|null  $mimes  the accepted types, a subset of `media.allowed_mimes`; null = all of them */
    public function storeBytes(string $bytes, MediaVisibility $visibility, ?array $mimes = null): StoredOriginal
    {
        $maxBytes = (int) config('media.max_bytes');
        if (strlen($bytes) > $maxBytes) {
            throw MediaException::tooLarge(strlen($bytes), $maxBytes);
        }

        $mime = (string) ((new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) ?: 'application/octet-stream');
        /** @var array<string, string> $allowed */
        $allowed = config('media.allowed_mimes', []);
        if ($mimes !== null) {
            $allowed = array_intersect_key($allowed, array_flip($mimes));
        }
        if (! isset($allowed[$mime])) {
            throw MediaException::unsupportedMime($mime, $mimes === null ? null : implode(', ', array_map(fn (string $type): string => strtoupper(substr($type, 6)), array_keys($allowed))));
        }
        $ext = $allowed[$mime];
        $this->probe($bytes);

        try {
            $image = $this->images->decodeBinary($bytes);
        } catch (ImageException) {
            throw MediaException::undecodable();
        }

        $maxDimension = (int) config('media.max_dimension');
        if ($image->width() > $maxDimension || $image->height() > $maxDimension) {
            throw MediaException::tooBig($image->width(), $image->height(), $maxDimension);
        }

        $encoded = (string) $this->encode($image->orient(), $mime);
        $sha256 = hash('sha256', $encoded);
        $disk = $visibility->disk();
        $key = config('media.paths.originals').'/'.$sha256.'.'.$ext;

        $stored = new StoredOriginal($sha256, $mime, $ext, $disk, $key, strlen($encoded), $image->width(), $image->height(), $encoded);
        $this->ensureStored($stored, $visibility);

        return $stored;
    }

    /**
     * Stores the object of `$stored` again when it is missing: a release of a shared private original may delete it
     * between the store and the caller's lock on the key (WP-84, SEC-REQ-016). The same bytes, so the same key. A
     * private original is `private` to caches, so a temporary URL's answer is never kept by a shared cache.
     */
    public function ensureStored(StoredOriginal $stored, MediaVisibility $visibility): void
    {
        $storage = Storage::disk($stored->disk);

        if ($stored->encoded === null || $storage->exists($stored->key)) {
            return;
        }

        $storage->put($stored->key, $stored->encoded, [
            'visibility' => $visibility->value,
            'ContentType' => $stored->mime,
            'CacheControl' => ($visibility === MediaVisibility::Private ? 'private' : 'public').', max-age=31536000, immutable',
        ]);
    }

    /** Refuses a declared canvas that is unreadable or too big, before anything decodes the bytes. */
    private function probe(string $bytes): void
    {
        $size = @getimagesizefromstring($bytes);

        if ($size === false || $size[0] <= 0 || $size[1] <= 0) {
            throw MediaException::undecodable();
        }

        [$width, $height] = $size;
        $maxDimension = (int) config('media.max_dimension');

        if ($width > $maxDimension || $height > $maxDimension) {
            throw MediaException::tooBig($width, $height, $maxDimension);
        }

        $maxPixels = (int) config('media.max_pixels');

        if ($width * $height > $maxPixels) {
            throw MediaException::tooManyPixels($width, $height, $maxPixels);
        }
    }

    /**
     * Re-encode in the original format: strips metadata and normalises the byte stream.
     */
    private function encode(ImageInterface $image, string $mime): EncodedImageInterface
    {
        return $image->encode(match ($mime) {
            'image/png' => new PngEncoder,
            'image/webp' => new WebpEncoder(quality: 90),
            'image/gif' => new GifEncoder,
            default => new JpegEncoder(quality: 90),
        });
    }
}
