<?php

namespace App\Telegram\Updates;

use App\Models\User;
use App\Telegram\Client\TelegramBot;

/**
 * What a handler of a private update is given (WP-51): the actor, the locale of the reply, the chat, the message (the
 * pressed one for a callback), the update id, the callback query id, the update itself and the bot. `answered` says
 * whether the callback query has been answered: the router answers it silently afterwards when nothing did, and never
 * twice. The conversation (`conversation()`) arrives with the conversation store in part B of WP-51.
 */
final class BotContext
{
    private bool $answered = false;

    public function __construct(
        public readonly User $user,
        public readonly string $locale,
        #[\SensitiveParameter] public readonly int $chatId,
        public readonly ?int $messageId,
        public readonly ?int $updateId,
        public readonly ?string $callbackQueryId,
        public readonly IncomingUpdate $update,
        public readonly TelegramBot $bot,
    ) {}

    public function answered(): bool
    {
        return $this->answered;
    }

    /** Records that the callback query has been answered (by a handler's reply or by the router). */
    public function markAnswered(): void
    {
        $this->answered = true;
    }
}
