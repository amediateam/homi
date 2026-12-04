<?php

use App\Enums\MediaVisibility;
use App\Exceptions\MediaException;
use App\Services\Media\HashedUploader;
use Illuminate\Support\Facades\Storage;

/*
 * WP-84, "Photos" (SEC-REQ-023): `HashedUploader` reads the declared canvas before decoding, so a small file declaring
 * a huge canvas is refused without the memory a decoder would take; this protects `POST /media` and the owner photos.
 */

/** A valid PNG header declaring `$width` × `$height`, with a few KB of image data that never fill the canvas. */
function declaredPng(int $width, int $height): string
{
    $chunk = fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

    return "\x89PNG\r\n\x1a\n"
        .$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
        .$chunk('IDAT', (string) gzcompress(random_bytes(3000)))
        .$chunk('IEND', '');
}

/** The code of the media exception `$store` throws, and the peak memory it took above the moment it started. */
function refusalOf(Closure $store): array
{
    gc_collect_cycles();
    $before = memory_get_usage();
    memory_reset_peak_usage();

    try {
        $store();
    } catch (MediaException $e) {
        return [$e->reason, memory_get_peak_usage() - $before];
    }

    return [null, memory_get_peak_usage() - $before];
}

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
});

it('refuses a PNG of a few KB declaring 50 000 × 50 000 as too_big, below 32 MB of peak memory, and stores nothing', function (): void {
    $bytes = declaredPng(50000, 50000);
    [$code, $peak] = refusalOf(fn () => app(HashedUploader::class)->storeBytes($bytes, MediaVisibility::Private));

    expect(strlen($bytes))->toBeLessThan(5000)
        ->and($code)->toBe('too_big')
        ->and($peak)->toBeLessThan(32 * 1024 * 1024)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('refuses a declared canvas above media.max_pixels whose sides are each allowed', function (): void {
    [$code, $peak] = refusalOf(fn () => app(HashedUploader::class)->storeBytes(declaredPng(7000, 7000), MediaVisibility::Private));

    expect($code)->toBe('too_big')
        ->and($peak)->toBeLessThan(32 * 1024 * 1024);
});

it('refuses a header that declares no canvas as undecodable before decoding', function (): void {
    $bytes = declaredPng(0, 0);

    expect(refusalOf(fn () => app(HashedUploader::class)->storeBytes($bytes, MediaVisibility::Private))[0])->toBe('undecodable');
});

it('refuses a GIF when the caller narrows the types, and still takes it for the media module', function (): void {
    $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
    $owner = refusalOf(fn () => app(HashedUploader::class)->storeBytes($gif, MediaVisibility::Private, ['image/jpeg', 'image/png', 'image/webp']));

    expect($owner[0])->toBe('unsupported_mime')
        ->and(app(HashedUploader::class)->storeBytes($gif, MediaVisibility::Private)->mime)->toBe('image/gif');
});
