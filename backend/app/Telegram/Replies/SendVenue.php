<?php

namespace App\Telegram\Replies;

/** A point on the map with a title and an address (`sendVenue`); both are plain text. */
final readonly class SendVenue implements Reply
{
    public function __construct(public float $latitude, public float $longitude, public string $title, public string $address) {}
}
