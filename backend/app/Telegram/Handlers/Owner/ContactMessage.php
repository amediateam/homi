<?php

namespace App\Telegram\Handlers\Owner;

use App\Enums\Telegram\ConversationKind;
use App\Services\Owner\OwnerVerificationService;
use App\Telegram\Handlers\Contracts\MessageHandler;
use App\Telegram\Keyboards\ReplyKeyboard;
use App\Telegram\Rendering\OwnerText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;

/**
 * A contact shared in the private chat (WP-56, BOT-077), with or without an open `/owner` conversation.
 *
 * The handler reads the contact as the ledger stored it (`IncomingUpdate::contact()`): whose contact it is and the keyed
 * hash of its number (WP-50) — never the number or a name. A contact is the sender's own when it is not forwarded,
 * names a `user_id` and that id is the sender's, and has a hash (SEC-REQ-011; Q-BOT-008, closed by specification):
 *
 * - own: `OwnerVerificationService::verify()` stores the hash and the date (the record of the user's consent: he shared
 *   his own number through the `request_contact` button), the reply is the outcome (TXT-BOT-078) and removes the reply
 *   keyboard (Q-BOT-037), and an open `Owner` conversation ends;
 * - anything else: `owner.not_own_contact`, nothing stored, an open conversation stays.
 *
 * A contact sent in a group never reaches a handler (WP-51's router, WP-52's `GroupChatHandler`). The reply is decided
 * from the update alone, so a retried update answers the same.
 */
final readonly class ContactMessage implements MessageHandler
{
    public function __construct(private OwnerVerificationService $owners) {}

    public function handle(BotContext $ctx, IncomingUpdate $update): array
    {
        $contact = $update->contact();
        $own = $contact !== null && ! $update->isForwarded() && $contact['user_id'] !== null
            && $contact['user_id'] === $update->fromId() && $contact['phone_hmac'] !== null;

        if (! $own) {
            return [new SendMessage(OwnerText::text('owner.not_own_contact', $ctx->locale))];
        }

        $outcome = $this->owners->verify($ctx->user, (string) $contact['phone_hmac']);
        $store = $ctx->conversation();

        if ($store->current()?->kind === ConversationKind::Owner) {
            $store->forget();
        }

        return [new SendMessage(OwnerText::outcome($outcome, $ctx->locale), ReplyKeyboard::remove())];
    }
}
