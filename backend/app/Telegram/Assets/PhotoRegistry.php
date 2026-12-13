<?php

namespace App\Telegram\Assets;

use App\Telegram\Client\TelegramBotIdentity;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use LogicException;

final readonly class PhotoRegistry
{
    public function __construct(private TelegramBotIdentity $identity) {}

    public function fileId(string $name): ?string
    {
        $id = Cache::get($this->key($name));

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** @return array{contents: string, filename: string} */
    public function file(string $name): array
    {
        $path = Config::get('telegram.assets.photos.'.$name.'.file');

        if (! is_string($path) || ! File::isFile(base_path($path))) {
            throw new LogicException('The Telegram photo asset is missing.');
        }

        return ['contents' => File::get(base_path($path)), 'filename' => basename($path)];
    }

    /** @param array<array-key, mixed> $message */
    public function remember(string $name, array $message): void
    {
        $photos = $message['photo'] ?? null;

        if (! is_array($photos)) {
            return;
        }

        foreach (array_reverse($photos) as $size) {
            $id = is_array($size) ? ($size['file_id'] ?? null) : null;

            if (is_string($id) && $id !== '') {
                Cache::forever($this->key($name), $id);

                return;
            }
        }
    }

    public function forget(string $name): void
    {
        Cache::forget($this->key($name));
    }

    private function key(string $name): string
    {
        return 'bot:photo:'.$this->identity->id().':'.$name;
    }
}
