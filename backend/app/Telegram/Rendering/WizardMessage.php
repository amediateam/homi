<?php

namespace App\Telegram\Rendering;

use App\Telegram\Keyboards\InlineKeyboard;
use Illuminate\Support\HtmlString;

/** A rendered radar wizard message (WP-54): its trusted HTML text and its keyboard. */
final readonly class WizardMessage
{
    public function __construct(public HtmlString $text, public InlineKeyboard $keyboard) {}
}
