<?php

namespace App\Telegram\Assets;

use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramBotIdentity;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * The bot's stickers by name (WP-51, "Assets"; BOT-010, Q-BOT-022), from `telegram.assets.stickers`. A `file_id`
 * belongs to one bot, so each is kept under `bot:asset:{bot_id}:{name}` in the default cache, without expiry:
 *
 * - a set entry (`{set, index}`) calls `getStickerSet` once and keeps the sticker at `index`. A set Telegram refuses
 *   (`400`) and an index past its end are kept as a miss for a day (`bot:asset_miss:{bot_id}:{name}`), so a broken
 *   asset costs one call a day, not one per send; a failure that is not a refusal is not kept;
 * - a file entry (`{file}`) has no id until the first send uploads it (`file()`); the responder then `remember()`s the
 *   id Telegram gave;
 * - a null or unknown entry is no sticker: the bot sends its text only.
 *
 * `forget()` drops one id (a cached id Telegram refused); `refresh()` (`telegram:assets:refresh`) drops this bot's ids
 * and misses of every configured sticker and keeps other bots' ones. `skipped()` logs `bot.sticker.skipped` (the
 * name and the reason) at most once per sticker and day.
 */
final readonly class StickerRegistry
{
    /** How long a missing sticker is kept as a miss, and the gap between two warnings about one sticker. */
    private const int MISS_SECONDS = 86400;

    public function __construct(private TelegramBot $bot, private TelegramBotIdentity $identity) {}

    /** The sticker's `file_id` for this bot, resolving a set entry on the first call; null for none (yet). */
    public function fileId(string $name): ?string
    {
        $cached = Cache::get($this->key($name));

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $entry = self::entry($name);

        if (! is_string($entry['set'] ?? null) || ! is_int($entry['index'] ?? null) || Cache::has($this->missKey($name))) {
            return null;
        }

        try {
            $set = $this->bot->getStickerSet(['name' => $entry['set']]);
        } catch (BadRequest $refused) {
            Cache::put($this->missKey($name), 1, self::MISS_SECONDS);

            throw $refused;
        }

        $stickers = is_array($set['stickers'] ?? null) ? array_values($set['stickers']) : [];
        $fileId = $stickers[$entry['index']]['file_id'] ?? null;

        if (! is_string($fileId) || $fileId === '') {
            Cache::put($this->missKey($name), 1, self::MISS_SECONDS);
            $this->skipped($name, 'index_out_of_range');

            return null;
        }

        Cache::forever($this->key($name), $fileId);

        return $fileId;
    }

    /**
     * The upload of a file entry: its bytes and file name, or null when the entry is not a file or the file is missing.
     *
     * @return array{contents: string, filename: string}|null
     */
    public function file(string $name): ?array
    {
        $path = self::entry($name)['file'] ?? null;

        if (! is_string($path) || $path === '' || ! File::isFile(base_path($path))) {
            return null;
        }

        return ['contents' => File::get(base_path($path)), 'filename' => $name.'.webp'];
    }

    /**
     * Keeps the `file_id` of the sticker Telegram answered an upload with.
     *
     * @param  array<array-key, mixed>  $message
     */
    public function remember(string $name, array $message): void
    {
        $fileId = is_array($message['sticker'] ?? null) ? ($message['sticker']['file_id'] ?? null) : null;

        if (is_string($fileId) && $fileId !== '') {
            Cache::forever($this->key($name), $fileId);
        }
    }

    public function forget(string $name): void
    {
        Cache::forget($this->key($name));
    }

    /** Drops this bot's ids of every configured sticker; returns how many names were cleared. */
    public function refresh(): int
    {
        $names = array_keys(Config::array('telegram.assets.stickers', []));

        foreach ($names as $name) {
            $this->forget((string) $name);
            Cache::forget($this->missKey((string) $name));
        }

        return count($names);
    }

    /** Logs a sticker that was not sent, at most once per sticker and day; the reason is a class name or a word. */
    public function skipped(string $name, string $reason): void
    {
        if (Cache::add('bot:asset_warning:'.$this->identity->id().':'.$name, 1, self::MISS_SECONDS)) {
            Log::warning('bot.sticker.skipped', ['name' => $name, 'reason' => $reason]);
        }
    }

    /** @return array<array-key, mixed> */
    private static function entry(string $name): array
    {
        $entry = Config::get('telegram.assets.stickers.'.$name);

        return is_array($entry) ? $entry : [];
    }

    private function missKey(string $name): string
    {
        return 'bot:asset_miss:'.$this->identity->id().':'.$name;
    }

    private function key(string $name): string
    {
        return 'bot:asset:'.$this->identity->id().':'.$name;
    }
}
