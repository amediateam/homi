<?php

namespace App\Enums\Delivery;

/**
 * The origin of a row of the delivered-card log (WP-53): a radar push, a digest row, a starter list, `/fav` or any other
 * number button, or a settings sample. Kept apart from `DeliveryOrigin` of WP-46: only radar origins enter the delivered set there.
 */
enum CardOrigin: string
{
    case Instant = 'instant';
    case Digest = 'digest';
    case Starter = 'starter';
    case Fav = 'fav';
    case Number = 'number';
    case Sample = 'sample';
}
