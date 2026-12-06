<?php

namespace App\Services\Delivery;

use App\Telegram\Rendering\ListingCardData;

/** The result of `CardSender::send()` (WP-53): sent (with the message id), the chat blocked, the listing unknown, or the source down. */
final readonly class CardSendResult
{
    public const string SENT = 'sent';

    public const string BLOCKED = 'blocked';

    public const string NOT_FOUND = 'not_found';

    public const string SOURCE_UNAVAILABLE = 'source_unavailable';

    /** @param  self::SENT|self::BLOCKED|self::NOT_FOUND|self::SOURCE_UNAVAILABLE  $status */
    public function __construct(public string $status, public ?int $messageId = null, public ?ListingCardData $card = null) {}
}
