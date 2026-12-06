<?php

namespace App\Telegram\Rendering;

/** The variant of a card (WP-53, "Rendering"), derived from the data on every render: withdrawn, rented by the viewer, or the default. */
enum CardVariant
{
    case Default;
    case Rented;
    case Withdrawn;

    public static function of(ListingCardData $card): self
    {
        return match (true) {
            $card->withdrawn => self::Withdrawn,
            $card->rentedByViewer => self::Rented,
            default => self::Default,
        };
    }
}
