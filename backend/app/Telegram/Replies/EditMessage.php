<?php

namespace App\Telegram\Replies;

use App\Telegram\Keyboards\InlineKeyboard;
use Illuminate\Support\HtmlString;

/**
 * `editMessageText` of the pressed message, or of `messageId` when given (the message a conversation edits,
 * BR-BOT-016). A message that is gone or can no longer be edited is skipped; "not modified" is success. With
 * `orSend` (WP-55: the poll «Нашли жильё?», whose reply must reach the user) such a message gets the text as a new
 * message instead.
 */
final readonly class EditMessage implements Reply
{
    public function __construct(public string|HtmlString $text, public ?InlineKeyboard $keyboard = null, public ?int $messageId = null, public bool $orSend = false) {}
}
