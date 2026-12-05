<?php

namespace App\Telegram\Replies;

use App\Telegram\Keyboards\InlineKeyboard;

/** `editMessageReplyMarkup` of the pressed message (or of `messageId`); a null keyboard removes the buttons. */
final readonly class EditKeyboard implements Reply
{
    public function __construct(public ?InlineKeyboard $keyboard = null, public ?int $messageId = null) {}
}
