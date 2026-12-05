<?php

namespace App\Console\Commands\Telegram;

use App\Telegram\Assets\StickerRegistry;
use Illuminate\Console\Command;

/**
 * Drops the cached sticker `file_id`s of this environment's bot (WP-51, "Assets"): after an asset or
 * TELEGRAM_STICKER_SET changed, the next send resolves each sticker again. Other bots' ids stay; no Bot API call.
 */
final class AssetsRefreshCommand extends Command
{
    /** @var string */
    protected $signature = 'telegram:assets:refresh';

    /** @var string */
    protected $description = 'Forget the cached sticker file ids of this bot, so they are resolved again (no Bot API call)';

    public function handle(StickerRegistry $stickers): int
    {
        $count = $stickers->refresh();
        $this->components->info("Cleared the cached file ids of {$count} sticker(s) of this bot.");

        return self::SUCCESS;
    }
}
