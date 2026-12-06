<?php

namespace App\Telegram\Replies;

/** A point on the map with a title and an address (`sendVenue`), both plain text; `replyTo` as a reply to that message. */
final readonly class SendVenue implements Reply
{
    public function __construct(public float $latitude, public float $longitude, public string $title, public string $address, public ?int $replyTo = null) {}
}
