<?php

namespace App\Telegram\Replies;

/**
 * A sticker of `telegram.assets.stickers` by its name, through `StickerRegistry`. Without an asset, or when Telegram
 * refuses it, nothing is sent and the next reply still goes.
 */
final readonly class SendSticker implements Reply
{
    public function __construct(public string $name) {}
}
