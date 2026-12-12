<?php

namespace App\Telegram\Handlers\Owner;

use App\Enums\Telegram\ConversationKind;
use App\Services\Owner\OwnerVerificationService;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Keyboards\ReplyKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\OwnerText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;

/**
 * `/owner` (WP-56, BOT-018).
 *
 * - Not verified (BOT-075): the intro (TXT-BOT-076) with the owner contact keyboard (BR-BOT-005) —
 *   `📱 Поделиться номером` (`request_contact`, BTN-073) / `Отмена` (BTN-074) — and the conversation `Owner` waiting
 *   for `contact` (replacing any other conversation). While it waits, every message goes to `OwnerCancelInput`, never
 *   to the free-text query of WP-55 (decision L4).
 * - Verified (BOT-078): TXT-BOT-079 with `🗑 Убрать номер` (`k1:ow:rm`, BTN-075); an `Owner` conversation still open
 *   is ended.
 *
 * Not a radar entry: answered while radars are off. A retried update begins no second conversation
 * (`ConversationStore::begin()` per ledger row).
 */
final readonly class OwnerCommand implements CommandHandler
{
    public function __construct(private OwnerVerificationService $owners) {}

    public function handle(BotContext $ctx, string $payload): array
    {
        $store = $ctx->conversation();

        if ($this->owners->statusOf($ctx->user) !== null) {
            if ($store->current()?->kind === ConversationKind::Owner) {
                $store->forget();
            }

            return [new SendMessage(OwnerText::status($ctx->locale), self::statusKeyboard($ctx->locale))];
        }

        $conversation = $store->begin(ConversationKind::Owner, null);
        $conversation->awaiting = 'contact';
        $store->update($conversation);

        return [new SendMessage(OwnerText::text('owner.intro', $ctx->locale), self::shareKeyboard($ctx->locale))];
    }

    public static function shareKeyboard(string $locale): ReplyKeyboard
    {
        return ReplyKeyboard::make()
            ->requestContact(BotText::plain('owner.share_number', [], $locale))
            ->row()
            ->text(BotText::plain('owner.cancel', [], $locale));
    }

    /** `🗑 Убрать номер` under the status of a verified owner. */
    public static function statusKeyboard(string $locale): InlineKeyboard
    {
        return InlineKeyboard::make()->callback(BotText::plain('owner.remove', [], $locale), CallbackCodec::encode('ow', 'rm'));
    }
}
