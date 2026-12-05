<?php

namespace App\Telegram\Replies;

/** The answer of a callback as a dialog the user closes (`answerCallbackQuery` with `show_alert: true`). */
final readonly class Alert implements Reply
{
    public function __construct(public string $text) {}
}
