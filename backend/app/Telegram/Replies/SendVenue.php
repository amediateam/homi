<?php

namespace App\Telegram\Replies;

use Closure;

/** A point on the map with a title and an address (`sendVenue`), both plain text; `replyTo` as a reply to that message. */
final readonly class SendVenue implements Reply
{
    /** @param (Closure(): void)|null $sent */
    public function __construct(
        public float $latitude,
        public float $longitude,
        public string $title,
        public string $address,
        public ?int $replyTo = null,
        public ?Closure $sent = null,
    ) {}
}
