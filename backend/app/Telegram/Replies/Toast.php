<?php

namespace App\Telegram\Replies;

/** The answer of a callback as a short notice (`answerCallbackQuery` with `text`, plain, at most 200 units). */
final readonly class Toast implements Reply
{
    public function __construct(public string $text) {}
}
