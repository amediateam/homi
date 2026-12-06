<?php

namespace App\Telegram\Handlers\Card;

use App\Telegram\Rendering\ListingCardData;
use App\Telegram\Replies\Reply;
use App\Telegram\Updates\BotContext;

/** One operation of a card button (WP-53): run by `CardCallback` on the card it loaded, once its common checks passed. */
interface CardOperation
{
    /** @return list<Reply> */
    public function run(BotContext $ctx, ListingCardData $card): array;
}
