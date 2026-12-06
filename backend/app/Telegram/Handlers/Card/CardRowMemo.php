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

    /**
     * Whether a newer press of the same operation on the same listing has run since this ledger row (security review
     * F3): a retry of an older row, its write done but its memo lost, must not undo the newer press. Ledger rows grow
     * in the order Telegram's updates arrive; the latest row per user, listing and operation is kept for as long as a
     * retry can come. A first run claims its row before it writes. A press without a ledger row is never superseded.
     */
    public static function superseded(BotContext $ctx, int $number, string $op): bool
    {
        if ($ctx->ledgerRowId === null) {
            return false;
        }

        $key = 'bot:cd:latest:'.$ctx->user->id.':'.$number.':'.$op;
        $latest = Cache::get($key);

        if (is_int($latest) && $latest > $ctx->ledgerRowId) {
            return true;
        }

        Cache::put($key, $ctx->ledgerRowId, self::ROW_SECONDS);

        return false;
    }

    private static function key(BotContext $ctx): string
    {
        return 'bot:cd:row:'.$ctx->ledgerRowId;
    }
}
