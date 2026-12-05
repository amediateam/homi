<?php

namespace App\Telegram\Replies;

/** A reaction on the user's message (`setMessageReaction`). */
final readonly class React implements Reply
{
    public function __construct(public string $emoji) {}
}
