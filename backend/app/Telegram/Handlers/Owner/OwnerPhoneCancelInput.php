<?php

namespace App\Telegram\Handlers\Owner;

use App\Enums\Telegram\ConversationKind;
use App\Enums\Telegram\UpdateKind;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Handlers\Contracts\MessageHandler;
use App\Telegram\Keyboards\ReplyKeyboard;
use App\Telegram\Rendering\OwnerText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Support\Facades\Cache;

final readonly class OwnerPhoneCancelInput implements MessageHandler
{
    public function __construct(
        private ContactMessage $contacts,
        private CabinetContactReply $cabinet,
        private BotMetrics $metrics,
    ) {}

    public function handle(BotContext $ctx, IncomingUpdate $update): array
    {
        if ($update->kind() === UpdateKind::Contact) {
            $replies = $this->contacts->cabinetReply($ctx, $update);

            if ($replies !== null) {
                return $replies;
            }

            if ($ctx->ledgerRowId === null || Cache::add('bot:owner_phone:no_window:'.$ctx->ledgerRowId, true, 3600)) {
                $this->metrics->increment('cabinet_contact_total', ['result' => 'no_window']);
            }

            return $this->cabinet->windowClosed($ctx);
        }

        self::end($ctx);

        return [new SendMessage(OwnerText::text('owner_phone.cancelled', $ctx->locale), ReplyKeyboard::remove())];
    }

    public static function end(BotContext $ctx): void
    {
        $store = $ctx->conversation();

        if ($store->current()?->kind === ConversationKind::OwnerPhone) {
            $store->forget();
        }
    }
}
