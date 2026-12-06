<?php

namespace App\Services\Delivery;

use App\Telegram\Client\TelegramBotIdentity;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What the bot hands Telegram for photo `i` of listing `n` (WP-53, "Photos"):
 *
 * 1. a cached `file_id` — `tg:photo:{bot id}:{n}:{i}`, kept 30 days; a `file_id` belongs to one bot, hence its id in
 *    the key;
 * 2. else, with `telegram.media.upload` off (staging, production), the media address: Telegram fetches it;
 * 3. else (local machines, tests, CI) the bytes, read from the same address (10 s, at most 10 MB) and uploaded.
 *
 * Only an `https` address on HOMI's media host is ever handed over or read — the hosts of `media.public_url`,
 * `legacy.media.public_url` and the public disk — so the bot never makes Telegram, or itself, fetch an address an
 * author or a channel wrote. An address that fails that check, or whose bytes cannot be read, is no input (null).
 *
 * The sender caches the `file_id` of a sent photo (`remember()`) and drops one Telegram refused (`forget()`). A cover
 * refused at card time flags the listing "photos gone" for a day (`markPhotosGone()`), so the next render is a text
 * card without `📷` (LB-BOT-006).
 */
final readonly class CardPhotoSource
{
    /** How long a listing stays flagged "photos gone" (LB-BOT-006): a day. */
    public const int GONE_SECONDS = 86_400;

    /** How long a `file_id` is kept: 30 days. */
    public const int FILE_ID_SECONDS = 2_592_000;

    /** The longest a photo is read for an upload. */
    public const int FETCH_TIMEOUT = 10;

    /** The largest photo uploaded: 10 MB, Telegram's limit for a photo. */
    public const int MAX_BYTES = 10 * 1024 * 1024;

    public static function key(int $number, int $index): string
    {
        return 'tg:photo:'.app(TelegramBotIdentity::class)->id().':'.$number.':'.$index;
    }

    public static function photosGone(int $number): bool
    {
        return Cache::has('tg:photos-gone:'.$number);
    }

    public static function markPhotosGone(int $number): void
    {
        Cache::put('tg:photos-gone:'.$number, true, self::GONE_SECONDS);
    }

    /** Whether the address is `https` on HOMI's media host, without a user part or a port. */
    public static function onMediaHost(string $url): bool
    {
        $parts = parse_url($url);

        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return false;
        }

        $host = strtolower($parts['host'] ?? '');

        return $host !== '' && in_array($host, self::mediaHosts(), true);
    }

    public function cached(int $number, int $index): ?string
    {
        $fileId = Cache::get(self::key($number, $index));

        return is_string($fileId) && $fileId !== '' ? $fileId : null;
    }

    /**
     * The input of the photo: the cached `file_id` unless `$fresh`, else the address or its bytes; null when the
     * address is not on the media host or cannot be read.
     */
    public function input(int $number, int $index, string $address, bool $fresh = false): ?PhotoInput
    {
        $cached = $fresh ? null : $this->cached($number, $index);

        if ($cached !== null) {
            return PhotoInput::fileId($cached);
        }

        if (! self::onMediaHost($address)) {
            return null;
        }

        if (! Config::boolean('telegram.media.upload', false)) {
            return PhotoInput::address($address);
        }

        $bytes = $this->read($address);

        return $bytes === null ? null : PhotoInput::upload($bytes);
    }

    /**
     * Caches the `file_id` of the largest size of a sent photo message.
     *
     * @param  array<array-key, mixed>  $message
     */
    public function remember(int $number, int $index, array $message): void
    {
        $sizes = is_array($message['photo'] ?? null) ? $message['photo'] : [];
        $largest = end($sizes);
        $fileId = is_array($largest) ? ($largest['file_id'] ?? null) : null;

        if (is_string($fileId) && preg_match('/^[A-Za-z0-9_-]{1,255}$/D', $fileId) === 1) {
            Cache::put(self::key($number, $index), $fileId, self::FILE_ID_SECONDS);
        }
    }

    public function forget(int $number, int $index): void
    {
        Cache::forget(self::key($number, $index));
    }

    private function read(string $address): ?string
    {
        try {
            $response = Http::timeout(self::FETCH_TIMEOUT)->connectTimeout(5)->withoutRedirecting()->get($address);
        } catch (Throwable $failure) {
            Log::warning('bot.card.photo_unreadable', ['exception_class' => $failure::class]);

            return null;
        }

        $bytes = $response->body();

        if (! $response->successful() || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            Log::warning('bot.card.photo_unreadable', ['status' => $response->status()]);

            return null;
        }

        return $bytes;
    }

    /** @return list<string> */
    private static function mediaHosts(): array
    {
        $hosts = [];

        foreach (['media.public_url', 'legacy.media.public_url', 'filesystems.disks.public.url'] as $key) {
            $url = Config::get($key);

            if (! is_string($url) || ! str_starts_with(strtolower($url), 'https://')) {
                continue;
            }

            $host = strtolower((string) parse_url($url, PHP_URL_HOST));

            if ($host !== '') {
                $hosts[] = $host;
            }
        }

        return $hosts;
    }
}
