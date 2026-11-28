<?php

namespace App\Services\Delivery;

use App\Models\User;
use App\Services\Delivery\Contracts\RadarSender;
use LogicException;

/**
 * No sender before the bot's sending package (WP-57): `DeliverRadarItems` and `radar:release` see this binding and
 * claim nothing, so the outbox rows wait untouched until a real sender is bound. Its methods are never called.
 */
final readonly class NullRadarSender implements RadarSender
{
    public function sendCard(User $user, OutboxItem $item): SentMessage
    {
        throw new LogicException('No radar sender is bound before WP-57.');
    }

    public function sendDigest(User $user, array $items): SentMessage
    {
        throw new LogicException('No radar sender is bound before WP-57.');
    }
}
