<?php

namespace App\Telegram\Handlers;

use App\Enums\Telegram\ConversationKind;
use App\Services\Privacy\ErasureService;
use App\Services\Telegram\BotCommandList;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\PrivacyText;
use App\Telegram\Replies\EditMessage;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Updates\BotContext;

/**
 * «Удалить мои данные» (WP-56, BOT-080): action `pv`, closed by specification (Q-BOT-001, SEC-REQ-039).
 *
 * - `dl` (BTN-076): the pressed message becomes `privacy.delete_confirm` (TXT-BOT-084) with `🗑 Да, удалить всё`
 *   (`k1:pv:dly`, style `danger`) · `✖️ Отмена` (`k1:pv:dln`), silently; the conversation `PrivacyDelete` holds that
 *   message's id (replacing any other conversation of the user; the session id of a replaced radar wizard is kept as
 *   `replaced_sid`, so the erasure can forget that wizard's save keys).
 * - `dln` on the message of the open confirmation: the last message of the policy with its button again; nothing deleted.
 * - `dly` on the message of the open confirmation, in this order: remember the chat, the message and the locale (they
 *   are the context's: the user row is about to go); `BotCommandList::resetChat()`; `ErasureService::erase($user,
 *   'bot')` — every registered table, the chat's ledger rows, and after the commit the user's cache keys including the
 *   bot's (`BotUserState`) and the queued PostHog person deletion; the conversation is forgotten; the message becomes
 *   `privacy.deleted` without buttons in the remembered locale.
 * - `dly` or `dln` anywhere else — pressed again, on an older policy message, forged — is the outdated alert
 *   (TXT-BOT-039) and deletes nothing.
 *
 * The bot deletes nothing itself except its chat-side state (decision 5). Not a radar entry.
 */
final readonly class PrivacyDeleteCallback implements CallbackHandler
{
    public function __construct(private ErasureService $erasure, private BotCommandList $commands, private PrivacyText $text) {}

    public function accepts(BotContext $ctx, CallbackPayload $payload): bool
    {
        return $payload->action === 'pv' && count($payload->args) === 1 && in_array($payload->args[0], ['dl', 'dly', 'dln'], true);
    }

    public function handle(BotContext $ctx, CallbackPayload $payload): array
    {
        $store = $ctx->conversation();

        if ($payload->args[0] === 'dl') {
            $replaced = $store->current();
            $wizard = $replaced !== null && in_array($replaced->kind, [ConversationKind::WizardNew, ConversationKind::WizardEdit], true) ? $replaced->sid : null;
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

        $locale = $ctx->locale;
        $this->commands->resetChat($ctx->user);
        $this->erasure->erase($ctx->user, 'bot');
        $store->forget();

        return [new SilentAnswer, new EditMessage(BotText::get('privacy.deleted', [], $locale))];
    }
}
