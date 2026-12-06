<?php

namespace App\Telegram\Conversations\RadarWizard;

use App\Telegram\Keyboards\InlineKeyboard;

/**
 * What a step shows (WP-54): its question and hint lines (catalogue HTML from `BotText::get()`, one paragraph each),
 * its own keyboard rows — the engine adds `◀️ Назад` · `✖️ Отмена` — and whether the frame (header and context line)
 * goes above it: the typed-amount prompt is shown without one (TXT-BOT-021).
 */
final readonly class StepView
{
    /** @param  list<string>  $lines */
    public function __construct(public array $lines, public InlineKeyboard $keyboard, public bool $framed = true) {}
}
