<?php

namespace App\Telegram\Handlers;

use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Keyboards\SupportButton;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;

/**
 * `/help` (WP-52, section 5; BOT-019, BOT-011): TXT-BOT-082 with the support username in `:support` and
 * `✉️ Написать в поддержку` — a `url` button, `primary`, built by `SupportButton` (BTN-034). While the support username
 * is empty or not a username (SEC-REQ-019) the answer is `bot.help.unavailable` without a button. An open conversation
 * stays as it is.
 */
final class HelpCommand implements CommandHandler
{
    public function handle(BotContext $ctx, string $payload): array
    {
        if (SupportButton::url() === null) {
            return [new SendMessage(BotText::get('help.unavailable', [], $ctx->locale))];
        }

        $keyboard = SupportButton::addTo(InlineKeyboard::make(), $ctx->locale, primary: true);

        return [new SendMessage(BotText::get('help.body', [], $ctx->locale), $keyboard)];
    }
}
