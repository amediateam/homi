<?php

namespace App\Telegram\Handlers;

use App\Enums\Telegram\ConversationKind;
use App\Jobs\Privacy\EraseUserFromBot;
use App\Services\Telegram\BotUserState;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\PrivacyText;
use App\Telegram\Replies\Alert;
use App\Telegram\Replies\EditMessage;
use App\Telegram\Replies\Responder;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Updates\BotContext;

/**
 * «Удалить мои данные» (WP-56, BOT-080): action `pv`, closed by specification (Q-BOT-001, SEC-REQ-039).
 *
 * - `dl` (BTN-076): the pressed message becomes `privacy.delete_confirm` (TXT-BOT-084) with `🗑 Да, удалить всё`
 *   (`k1:pv:dly`, style `danger`) · `✖️ Отмена` (`k1:pv:dln`), silently; the conversation `PrivacyDelete` holds that
 *   message's id (replacing any other conversation of the user; the session id of a replaced radar wizard is kept as
 *   `replaced_sid`, so the erasure can forget that wizard's save keys — carried on when `dl` replaces an earlier
 *   `PrivacyDelete`, R8).
 * - `dln` on the message of the open confirmation: the last message of the policy with its button again; nothing deleted.
 * - `dly` claims the erasure, closes the confirmation, acknowledges the press with `privacy.deleting`, and queues
 *   the job with the chat, message and locale needed for the final edit (WP-89 R9). A second confirmation while the
 *   claim is live alerts with `privacy.delete_running` and leaves the message alone (R14).
 * - `dly` or `dln` anywhere else — pressed again, on an older policy message, forged — is the outdated alert
 *   (TXT-BOT-039) and deletes nothing.
 *
 * The bot deletes nothing itself except its chat-side state (decision 5). Not a radar entry; registered `blockFree`, so
 * an operator-blocked user can erase his data (S2) — the block survives the erasure (DEC-116).
 */
final readonly class PrivacyDeleteCallback implements CallbackHandler
{
    public function __construct(private PrivacyText $text, private Responder $responder) {}

    public function accepts(BotContext $ctx, CallbackPayload $payload): bool
    {
        return $payload->action === 'pv' && count($payload->args) === 1 && in_array($payload->args[0], ['dl', 'dly', 'dln'], true);
    }

    public function handle(BotContext $ctx, CallbackPayload $payload): array
    {
        $store = $ctx->conversation();

        if ($payload->args[0] === 'dl') {
            $replaced = $store->current();
            $wizard = match (true) {
                $replaced === null => null,
                in_array($replaced->kind, [ConversationKind::WizardNew, ConversationKind::WizardEdit], true) => $replaced->sid,
                $replaced->kind === ConversationKind::PrivacyDelete && is_string($replaced->data['replaced_sid'] ?? null) => $replaced->data['replaced_sid'],
                default => null,
            };
            $store->begin(ConversationKind::PrivacyDelete, $ctx->messageId, $wizard === null ? [] : ['replaced_sid' => $wizard]);
            $keyboard = InlineKeyboard::make()
                ->callback(BotText::plain('privacy.delete_yes', [], $ctx->locale), CallbackCodec::encode('pv', 'dly'))->danger()
                ->callback(BotText::plain('privacy.delete_cancel', [], $ctx->locale), CallbackCodec::encode('pv', 'dln'));

            return [new SilentAnswer, new EditMessage(BotText::get('privacy.delete_confirm', [], $ctx->locale), $keyboard)];
        }

        $conversation = $store->current();

        if ($conversation?->kind !== ConversationKind::PrivacyDelete || $ctx->messageId === null || $conversation->messageId !== $ctx->messageId) {
            return StaleCallbackHandler::replies($ctx->locale);
        }

        if ($payload->args[0] === 'dln') {
            $store->forget();
            $messages = $this->text->messages($ctx->locale);

            return [new SilentAnswer, new EditMessage(end($messages), PrivacyCommand::deleteKeyboard($ctx->locale))];
        }

        $claimExpiresAt = now()->getTimestamp() + BotUserState::ERASURE_SECONDS;
        $token = BotUserState::startErasure($ctx->user->id);
        if ($token === null) {
            return [new Alert(BotText::plain('privacy.delete_running', [], $ctx->locale))];
        }

        $wizard = $conversation->data['replaced_sid'] ?? null;
        if (is_string($wizard) && $wizard !== '') {
            BotUserState::forgetWizard($ctx->user->id, $wizard);
        }
        $store->forget();

        try {
            $this->responder->send($ctx, [new SilentAnswer, new EditMessage(BotText::get('privacy.deleting', [], $ctx->locale), InlineKeyboard::make())]);
        } finally {
            EraseUserFromBot::dispatch($ctx->user->id, $ctx->chatId, $ctx->messageId, $ctx->locale, $token, $claimExpiresAt);
        }

        return [];
    }
}
