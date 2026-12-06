<?php

namespace App\Telegram\Handlers\Card;

use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Cache;

/**
 * What a card press decided, kept with its ledger row (WP-53, "every write is idempotent per ledger row"): the write
 * of a press runs once, and its retry answers what the first run decided instead of deciding again — so a retried old
 * press never overwrites a later one and a first vote is never answered «Уже отмечено» by its own retry. A press
 * without a ledger row (none in production) decides every time.
 */
final class CardRowMemo
{
    /** Longer than every retry of the job. */
    private const int ROW_SECONDS = 3600;

    public static function get(BotContext $ctx): ?string
    {
        $outcome = $ctx->ledgerRowId === null ? null : Cache::get(self::key($ctx));

        return is_string($outcome) ? $outcome : null;
    }

    public static function put(BotContext $ctx, string $outcome): void
    {
        if ($ctx->ledgerRowId !== null) {
            Cache::put(self::key($ctx), $outcome, self::ROW_SECONDS);
        }
    }

    private static function key(BotContext $ctx): string
    {
        return 'bot:cd:row:'.$ctx->ledgerRowId;
    }
}
