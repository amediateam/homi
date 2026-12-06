<?php

namespace App\Telegram\Rendering;

use App\Telegram\Keyboards\InlineKeyboard;

/**
 * A rendered card (WP-53): a photo with the card as caption (`isPhoto`, `photo` = the cover's media address) or a text,
 * its HTML within the limit of its kind, and its keyboard (none in the `Withdrawn` variant).
 */
final readonly class CardMessage
{
    public function __construct(
        public bool $isPhoto,
        public ?string $photo,
        public string $html,
        public ?InlineKeyboard $keyboard,
        public CardVariant $variant,
    ) {}
}
