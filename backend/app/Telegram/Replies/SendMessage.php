<?php

namespace App\Telegram\Replies;

use App\Telegram\Keyboards\Keyboard;
use Illuminate\Support\HtmlString;

/** A new message in the chat: `sendMessage` with `parse_mode` HTML; `silent` sends it without a notification. */
final readonly class SendMessage implements Reply
{
    public function __construct(public string|HtmlString $text, public ?Keyboard $keyboard = null, public bool $silent = false) {}
}
