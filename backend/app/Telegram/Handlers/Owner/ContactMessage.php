<?php

namespace App\Telegram\Handlers\Owner;

use App\Enums\Telegram\ConversationKind;
use App\Services\Owner\OwnerVerificationService;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Handlers\Contracts\MessageHandler;
use App\Telegram\Keyboards\ReplyKeyboard;
use App\Telegram\Rendering\OwnerText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;

/**
 * A contact shared in the private chat (WP-56, BOT-077).
 *
 * The handler reads the contact as the ledger stored it (`IncomingUpdate::contact()`): whether it is the sender's own
 * and the keyed hash of its number (WP-50) — never the number, a name or the contact's Telegram id. A contact is the
 * sender's own when its `user_id` was the sender's id (`is_own`, security review S10), it is neither forwarded nor sent
 * through an inline bot (`via_bot`, S17), and it has a hash (SEC-REQ-011; Q-BOT-008, closed by specification).
 *
 * A contact is stored only while the `Owner` conversation awaits one (security review S6) — `OwnerCancelInput` hands it
 * to `verifyIn()`:
 *
 * - own: `OwnerVerificationService::verify()` stores the hash, the date and the consent version (the record of the
 *   user's consent: he shared his own number through the `request_contact` button under the intro), the reply is the
 *   outcome (TXT-BOT-078) and removes the reply keyboard (Q-BOT-037), and the conversation ends;
 * - anything else: `owner.not_own_contact`, nothing stored, the conversation stays.
 *
 * Outside the conversation (`handle()`, the message handler of `Contact`) nothing is stored: an own contact opens
 * `/owner` as the command does — the intro with the keyboard and the conversation, or the status of a verified owner —
 * so the consent is always given under the intro; any other contact gets `owner.not_own_contact`. A retry of that
 * update reaches `verifyIn()` (the conversation it opened now awaits a contact) and answers the intro again: the
 * conversation's `ledgerRow` is the update's own.
 *
 * A contact sent in a group never reaches a handler (WP-51's router, WP-52's `GroupChatHandler`). The reply is decided
 * from the update and the conversation alone, so a retried update answers the same.
 */
final readonly class ContactMessage implements MessageHandler
{
    public function __construct(
        private OwnerVerificationService $owners,
        private OwnerCommand $command,
        private CabinetContactReply $cabinet,
    ) {}

    public function handle(BotContext $ctx, IncomingUpdate $update): array
    {
        $replies = $this->cabinetReply($ctx, $update);

        if ($replies !== null) {
            return $replies;
        }

        if (self::ownHash($update) === null) {
            return [new SendMessage(OwnerText::text('owner.not_own_contact', $ctx->locale))];
        }

        return $this->command->handle($ctx, '');
    }

    /**
     * The contact awaited by the `Owner` conversation: verified when it is the sender's own.
     *
     * @return list<object>
     */
    public function verifyIn(BotContext $ctx, IncomingUpdate $update): array
    {
        $replies = $this->cabinetReply($ctx, $update);

        if ($replies !== null) {
            return $replies;
        }

        $current = $ctx->conversation()->current();

        // This very update opened the conversation (an own contact outside it, `handle()`), and its run failed before
        // the intro reached the user: the retry, which the router now hands to the awaited input, answers as the first
        // run did — the intro, nothing stored. The consent is only ever given under an intro the user saw.
        if ($ctx->ledgerRowId !== null && $current?->kind === ConversationKind::Owner && $current->ledgerRow === $ctx->ledgerRowId) {
            return $this->command->handle($ctx, '');
        }

        $hash = self::ownHash($update);

        if ($hash === null) {
            return [new SendMessage(OwnerText::text('owner.not_own_contact', $ctx->locale))];
        }

        $outcome = $this->owners->verify($ctx->user, $hash);
        app(BotEvents::class)->add($ctx->user, 'bot_owner_verified', ['outcome' => $outcome->isVerified() ? 'verified' : 'refused']);
        $store = $ctx->conversation();

        if ($store->current()?->kind === ConversationKind::Owner) {
            $store->forget();
        }

        return [new SendMessage(OwnerText::outcome($outcome, $ctx->locale), ReplyKeyboard::remove())];
    }

    /** @return list<SendMessage>|null */
    public function cabinetReply(BotContext $ctx, IncomingUpdate $update): ?array
    {
        $marker = $update->cabinetContact();

        return $marker === null ? null : $this->cabinet->for($ctx, $marker);
    }

    /** The hash of the sender's own contact, else null. */
    private static function ownHash(IncomingUpdate $update): ?string
    {
        $contact = $update->contact();

        if ($contact === null || ! $contact['is_own'] || $update->isForwarded() || $update->viaBot()) {
            return null;
        }

        return $contact['phone_hmac'];
    }
}
