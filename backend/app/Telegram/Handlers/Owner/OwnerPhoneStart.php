<?php

namespace App\Telegram\Handlers\Owner;

use App\Services\Owner\PhoneWindow;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;

final readonly class OwnerPhoneStart
{
    public function __construct(private PhoneWindow $windows, private CabinetContactReply $cabinet) {}

    /** @return list<SendMessage> */
    public function replies(BotContext $ctx): array
    {
        return $this->windows->hasOpenWindow($ctx->user)
            ? [CabinetContactReply::prompt($ctx, 'owner_phone.prompt')]
            : $this->cabinet->windowClosed($ctx);
    }
}
