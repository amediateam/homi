<?php

namespace App\Telegram\Handlers\Owner;

use App\Enums\Telegram\ConversationKind;
use App\Enums\Telegram\UpdateKind;
use App\Telegram\Handlers\Contracts\MessageHandler;
use App\Telegram\Keyboards\ReplyKeyboard;
use App\Telegram\Rendering\OwnerText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;

/**
 * The awaited input of the `/owner` conversation (WP-56, kind `Owner`, `awaiting = contact`): the router gives it every
 * text, voice, contact and other message while the intro is open, before the message handler of the kind.
 *
 * - A contact goes on to `ContactMessage::verifyIn()` (BOT-077), the only place a contact is stored (S6).
 * - Anything else — the reply button `Отмена` arriving as text (BOT-076), any other text, a typed phone number
 *   included, a voice, a photo — ends the conversation with TXT-BOT-077 and removes the reply keyboard. It never
 *   reaches the free-text or voice query of WP-55: no language model, no `ParseUserQuery`, no «скоро» (decision L4),
 *   and a typed number is neither read nor stored (only a shared contact verifies).
 *
 * It is also the handler of the label `owner.cancel` (R1): `Отмена` in any language after the conversation expired
 * gets the same TXT-BOT-077 with the keyboard removed, never the free-text query or «скоро».
 *
 * Commands are not taken (no `TakesCommands`): they run as usual and leave the conversation open. The reply is decided
 * from the update alone, so a retried update, which the router sends here again, answers the same.
 */
final readonly class OwnerCancelInput implements MessageHandler
{
    public function __construct(private ContactMessage $contacts) {}

    public function handle(BotContext $ctx, IncomingUpdate $update): array
    {
        if ($update->kind() === UpdateKind::Contact) {
            return $this->contacts->verifyIn($ctx, $update);
        }

        $store = $ctx->conversation();

        if ($store->current()?->kind === ConversationKind::Owner) {
            $store->forget();
        }

        return [new SendMessage(OwnerText::text('owner.declined', $ctx->locale), ReplyKeyboard::remove())];
    }
}
