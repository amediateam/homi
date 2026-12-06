<?php

namespace App\Telegram\Handlers;

use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\DeepLinks\MiniAppUrl;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Updates\BotContext;

/**
 * The answer to what the bot cannot do yet (WP-52, section 9): a command of `bot.interim_commands` (through
 * `CommandFallback`) gets one new message `bot.interim.use_app` with `📱 Открыть приложение` — a `web_app` button to
 * `MiniAppUrl::home()`, left out while the address is unset. The button `k1:nw` (`📡 Включить радар` of the welcome,
 * `➕ Новый радар` of the not-understood reply) gets a silent answer and the same message; the message it sits on stays.
 * Not a radar entry: the radar switch of DEC-51 does not change it. WP-54 takes `nw` over when it removes `new` from the
 * list. Sends the same replies on every run, so a retry of the update repeats nothing.
 *
 * WP-54 registers `sb` here too, as WP-52 did `nw`: the buttons under a radar saved in the bot (`📡 Радар`,
 * `📡 Открыть радар`) get the same answer until WP-55 replaces the registration.
 */
final class InterimHandler implements CallbackHandler, CommandHandler
{
    /** The buttons of a saved radar (WP-54) until WP-55 takes `sb` over: `0:ls` (the list) and `<radar>:op` (open it). */
    private const string SAVED = '/^(?:0:ls|[0-9A-HJKMNP-TV-Z]{26}:op)$/D';

    public function accepts(BotContext $ctx, CallbackPayload $payload): bool
    {
        return ($payload->action === 'nw' && $payload->args === [])
            || ($payload->action === 'sb' && count($payload->args) === 2 && preg_match(self::SAVED, $payload->args[0].':'.$payload->args[1]) === 1);
    }

    /** @param  string|CallbackPayload  $payload  the command's text, or the pressed `k1:nw` or `k1:sb:…` */
    public function handle(BotContext $ctx, string|CallbackPayload $payload): array
    {
        $message = self::message($ctx->locale);

        return $payload instanceof CallbackPayload ? [new SilentAnswer, $message] : [$message];
    }

    public static function message(string $locale): SendMessage
    {
        $url = MiniAppUrl::home();
        $keyboard = $url === null ? null : InlineKeyboard::make()->webApp(BotText::plain('buttons.open_application', [], $locale), $url);

        return new SendMessage(BotText::get('interim.use_app', [], $locale), $keyboard);
    }
}
