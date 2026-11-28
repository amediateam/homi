<?php

namespace App\Enums\Delivery;

/**
 * What sent a listing to the user's chat (WP-46, `radar_deliveries.origin`; task `KV-BE-109`): a radar's instant card,
 * a digest message (held over quiet hours or at a digest hour), or the starter list a radar write sends at once (the
 * bot's wizard, WP-54). Only these radar origins enter the delivered set.
 */
enum DeliveryOrigin: string
{
    case Instant = 'instant';
    case Digest = 'digest';
    case Starter = 'starter';
}
