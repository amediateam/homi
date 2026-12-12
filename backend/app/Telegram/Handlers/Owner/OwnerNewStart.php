<?php

namespace App\Telegram\Handlers\Owner;

use App\Telegram\DeepLinks\MiniAppUrl;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\OwnerText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;

final class OwnerNewStart
{
    public function reply(BotContext $ctx): SendMessage
    {
        $url = MiniAppUrl::ownerNew();
        $keyboard = $url === null ? null : InlineKeyboard::make()->webApp(BotText::plain('owner_new.button', [], $ctx->locale), $url);

        return new SendMessage(OwnerText::text('owner_new.body', $ctx->locale), $keyboard);
    }
}
