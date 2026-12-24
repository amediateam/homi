<?php

namespace App\Telegram\Rendering;

use App\Telegram\Keyboards\InlineKeyboard;

/**
 * A listing card rendered as a rich message (WP-66): the `rich_message` of `sendRichMessage` or `editMessageText`, and
 * the keyboard under it (none in the `Withdrawn` variant).
 *
 * @phpstan-import-type RichMessage from RichBlocks
 */
final readonly class RichCard
{
    /** @param  RichMessage  $message */
    public function __construct(public array $message, public ?InlineKeyboard $keyboard, public CardVariant $variant) {}
}
