<?php

namespace App\Enums\Delivery;

/**
 * The origin of a row of the delivered-card log (WP-53): a radar push, a digest row, a starter list, `/fav` or any other
 * number button, or a settings sample. Kept apart from `DeliveryOrigin` of WP-46: only radar origins enter the delivered set there.
 *
 * WP-57 (G1) adds two rows that are not cards but carry a listing: `phone`, the reply of «Показать контакт» (the number
 * or the call link), and `album`, one row per photo message of an album. Only a takedown edits them.
 */
enum CardOrigin: string
{
    case Instant = 'instant';
    case Digest = 'digest';
    case Starter = 'starter';
    case Fav = 'fav';
    case Number = 'number';
    case Sample = 'sample';
    case Phone = 'phone';
    case Album = 'album';

    /**
     * The origins of a single listing card with its own keyboard: not a digest row, not a phone reply, not an album photo.
     *
     * @return list<self>
     */
    public static function cards(): array
    {
        return [self::Instant, self::Starter, self::Fav, self::Number, self::Sample];
    }

    /** Whether the row is a message that only accompanies a card (the phone reply or an album photo). */
    public function isCompanion(): bool
    {
        return $this === self::Phone || $this === self::Album;
    }
}
