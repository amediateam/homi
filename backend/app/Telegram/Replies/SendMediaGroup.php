<?php

namespace App\Telegram\Replies;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\HtmlString;
use InvalidArgumentException;

/**
 * An album of 2 to 10 photos (`sendMediaGroup`); the caption goes on the first one. A photo is a Telegram `file_id` or
 * an `https` address on HOMI's media host (the host of `filesystems.disks.public.url`, from MEDIA_PUBLIC_URL), so the
 * bot never makes Telegram fetch an address an author or a channel wrote; anything else throws when the reply is built.
 */
final readonly class SendMediaGroup implements Reply
{
    private const string FILE_ID = '/^[A-Za-z0-9_-]{1,255}$/D';

    /** @param  list<string>  $photos */
    public function __construct(public array $photos, public string|HtmlString|null $caption = null)
    {
        foreach ($photos as $photo) {
            if (preg_match(self::FILE_ID, $photo) !== 1 && ! self::onMediaHost($photo)) {
                throw new InvalidArgumentException('An album photo is a Telegram file id or an https address of the media host.');
            }
        }
    }

    private static function onMediaHost(string $url): bool
    {
        $parts = parse_url($url);
        $media = parse_url((string) Config::get('filesystems.disks.public.url'), PHP_URL_HOST);

        if (! is_array($parts) || ! is_string($media) || $media === '' || strtolower($parts['scheme'] ?? '') !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return false;
        }

        return strtolower($parts['host'] ?? '') === strtolower($media);
    }
}
