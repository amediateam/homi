<?php

namespace App\Telegram\Handlers\Owner;

use App\Enums\Locale;
use App\Enums\Telegram\ConversationKind;
use App\Enums\Telegram\UpdateKind;
use App\Telegram\Handlers\Contracts\MessageHandler;
use App\Telegram\Keyboards\ReplyKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\OwnerText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;

final readonly class OwnerPhoneCancelInput implements MessageHandler
{
    public function __construct(private ContactMessage $contacts, private CabinetContactReply $cabinet) {}

    public function handle(BotContext $ctx, IncomingUpdate $update): array
    {
        if ($update->kind() === UpdateKind::Contact) {
            return $this->contacts->cabinetReply($ctx, $update) ?? $this->cabinet->windowClosed($ctx);
        }

        self::end($ctx);

        return [new SendMessage(OwnerText::text('owner_phone.cancelled', $ctx->locale), ReplyKeyboard::remove())];
    }

    public static function continues(IncomingUpdate $update, UpdateKind $kind): bool
    {
        if ($kind === UpdateKind::Contact) {
            return false;
        }

        $text = trim((string) $update->text());

        foreach (Locale::cases() as $locale) {
            if ($text === BotText::plain('owner.cancel', [], $locale->value)) {
                return false;
            }
        }

        return true;
    }

    public static function end(BotContext $ctx): void
    {
        $store = $ctx->conversation();

        if ($store->current()?->kind === ConversationKind::OwnerPhone) {
            $store->forget();
        }
    }
}
