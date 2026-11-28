<?php

namespace App\Services\Delivery;

/** The Telegram message a send made (WP-46): its chat and message id, which the delivered set keeps. */
final readonly class SentMessage
{
    public function __construct(public int $chatId, public int $messageId) {}
}
