<?php

namespace App\Services\Delivery;

/**
 * What Telegram is handed for one photo (WP-53, "Photos"): a `file_id` of this bot (`cached`), the media address, or
 * the bytes read from it (`file`, a multipart upload under `filename`).
 */
final readonly class PhotoInput
{
    /** @param  array{contents: string, filename: string}|null  $file */
    private function __construct(public ?string $value, public ?array $file, public bool $cached) {}

    public static function fileId(string $fileId): self
    {
        return new self($fileId, null, true);
    }

    public static function address(string $url): self
    {
        return new self($url, null, false);
    }

    public static function upload(string $bytes): self
    {
        return new self(null, ['contents' => $bytes, 'filename' => 'photo.jpg'], false);
    }

    /** The value of the `photo` or `media` field: the `file_id` or address, or `attach://<name>` for an upload. */
    public function field(string $attachName): string
    {
        return $this->file === null ? (string) $this->value : 'attach://'.$attachName;
    }
}
