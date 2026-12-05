<?php

namespace App\Telegram\Handlers;

use App\Telegram\DeepLinks\MiniAppUrl;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;

/**
 * `/app` (WP-52, section 5; BOT-013): TXT-BOT-009 with `📱 Открыть приложение` — a `web_app` button in the default style
 * to `MiniAppUrl::home()` (BTN-005), left out while the address is unset. An open conversation stays as it is.
 */
final class AppCommand implements CommandHandler
{
    public function handle(BotContext $ctx, string $payload): array
    {
        $url = MiniAppUrl::home();
        $keyboard = $url === null ? null : InlineKeyboard::make()->webApp(BotText::plain('buttons.open_application', [], $ctx->locale), $url);

        return [new SendMessage(BotText::get('app.body', [], $ctx->locale), $keyboard)];
    }
}
