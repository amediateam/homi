<?php

namespace App\Services\Media;

/**
 * Result of storing an original image: content-addressed key plus the facts needed for the DB row. `encoded` holds the
 * stored bytes for the request that stored them, so a caller that takes the key's lock afterwards can store the same
 * object again when a release deleted it meanwhile (`HashedUploader::ensureStored()`, WP-84); it is never persisted.
 */
final readonly class StoredOriginal
{
    public function __construct(
        public string $sha256,
        public string $mime,
        public string $ext,
        public string $disk,
        public string $key,
        public int $bytes,
        public ?int $width,
        public ?int $height,
        public ?string $encoded = null,
    ) {}
}
