<?php

namespace App\Telegram\Updates;

use App\Models\User;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Conversations\ConversationStore;

/**
 * What a handler of a private update is given (WP-51): the actor, the locale of the reply, the chat, the message (the
 * pressed one for a callback), the update id, the callback query id, the update itself and the bot. `answered` says
 * whether the callback query has been answered: the router answers it silently afterwards when nothing did, and never
 * twice. `conversation()` is the actor's conversation store with this bot (one conversation per user, WP-51).
 * `ledgerRowId` is the update's row of `telegram_updates`: the responder counts the replies done per row, so a retry of
 * the job does not send them again.
 */
final class BotContext
{
    private bool $answered = false;

    private ?ConversationStore $conversation = null;

    public function __construct(
        public readonly User $user,
        public readonly string $locale,
        #[\SensitiveParameter] public readonly int $chatId,
        public readonly ?int $messageId,
        public readonly ?int $updateId,
        public readonly ?string $callbackQueryId,
        public readonly IncomingUpdate $update,
        public readonly TelegramBot $bot,
        public readonly ?int $ledgerRowId = null,
    ) {}

    /** The store of the actor's one conversation with this bot: `current()`, `begin()`, `update()`, `matches()`. */
    public function conversation(): ConversationStore
    {
        return $this->conversation ??= ConversationStore::for($this->user->id, ledgerRowId: $this->ledgerRowId);
    }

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
