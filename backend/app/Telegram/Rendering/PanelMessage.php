<?php

namespace App\Telegram\Rendering;

use App\Telegram\Keyboards\InlineKeyboard;
use Illuminate\Support\HtmlString;

/** A rendered `/settings` panel (WP-56): its trusted HTML text and its keyboard. */
final readonly class PanelMessage
{
    public function __construct(public HtmlString $text, public InlineKeyboard $keyboard) {}
}
