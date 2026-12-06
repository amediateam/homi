<?php

namespace App\Telegram\Handlers\Card;

use App\Models\BotListingMessage;
use App\Services\Listings\ListingOpens;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Cache;

/**
 * Whether a press may redraw the pressed message as the full card of its listing (WP-53, security review F1). The
 * callback data names any number, and a redraw shows the whole card, so a forged press on any message would open
 * cards around the daily cap of DEC-126. A copy the delivered-card log holds for this user, chat, message and number
 * (a card the bot sent: `ln`, `/start`, a radar) is redrawn for free; any other is a card open through `ListingOpens`
 * — free when the listing was opened inside the window, refused past the cap, otherwise counted. The log forgets
 * the chat and message after 30 days (`PruneRadars`), so a press on an older copy counts as an open too.
 *
 * Decided once per ledger row (`bot:cd:copy:row:<row>`), so a retry neither counts again nor changes its answer.
 */
final readonly class CardCopyGate
{
    private const int ROW_SECONDS = 3600;

    public function __construct(private ListingOpens $opens) {}

    /**
     * `$number` is the listing the source answered, `$pressed` the number in the callback data: a merged listing is
     * answered under another number than the one its copy was sent with, and the copy's log row holds the latter.
     */
    public function allows(BotContext $ctx, int $number, ?int $pressed = null): bool
    {
        $memo = $ctx->ledgerRowId === null ? null : 'bot:cd:copy:row:'.$ctx->ledgerRowId;
        $kept = $memo === null ? null : Cache::get($memo);

        if (is_string($kept)) {
            return $kept === 'allowed';
        }

        $allowed = $this->logged($ctx, array_values(array_unique(array_filter([$number, $pressed], static fn (?int $n): bool => $n !== null)))) || $this->open($ctx, $number);

        if ($memo !== null) {
            Cache::put($memo, $allowed ? 'allowed' : 'refused', self::ROW_SECONDS);
        }

        return $allowed;
    }

    /** @param  list<int>  $numbers */
    private function logged(BotContext $ctx, array $numbers): bool
    {
        return $ctx->messageId !== null && BotListingMessage::query()
            ->where('user_id', $ctx->user->id)
            ->where('chat_id', $ctx->chatId)
            ->where('message_id', $ctx->messageId)
            ->whereIn('listing_number', $numbers)
            ->exists();
    }

    private function open(BotContext $ctx, int $number): bool
    {
        if ($this->opens->refusal($ctx->user, $number) !== null) {
            return false;
        }

        $this->opens->count($ctx->user, $number);

        return true;
    }
}
