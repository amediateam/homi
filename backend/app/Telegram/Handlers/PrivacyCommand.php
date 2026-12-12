<?php

namespace App\Telegram\Handlers;

use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\PrivacyText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;

/**
 * `/privacy` (WP-56, BOT-020): the policy (TXT-BOT-083, `PrivacyText`) in the user's language, as one message or, when
 * longer than 4 096 characters, as several cut between paragraphs, with `🗑 Удалить мои данные` (`k1:pv:dl`, BTN-076)
 * under the last. Not a radar entry. The bot's only gate is an operator's block (WP-51); every other refusal of the
 * access gate (paused, private, invite, full, no chat) never stops a bot handler, so the policy is answered then too.
 */
final readonly class PrivacyCommand implements CommandHandler
{
    public function __construct(private PrivacyText $text) {}

    public function handle(BotContext $ctx, string $payload): array
    {
        $messages = $this->text->messages($ctx->locale);
        $last = array_pop($messages);
        $replies = array_map(fn ($message): SendMessage => new SendMessage($message), $messages);
        $replies[] = new SendMessage($last, self::deleteKeyboard($ctx->locale));

        return $replies;
    }

    /** `🗑 Удалить мои данные` under the last message of the policy. */
    public static function deleteKeyboard(string $locale): InlineKeyboard
    {
        return InlineKeyboard::make()->callback(BotText::plain('privacy.delete_button', [], $locale), CallbackCodec::encode('pv', 'dl'));
    }
}
