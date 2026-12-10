<?php

namespace App\Telegram\Handlers\Subs;

use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Cache;

/**
 * What a press of a radar screen decided, kept with its ledger row (WP-55; the pattern of WP-53's `CardRowMemo`): the
 * write of a press runs once, and its retry rebuilds its replies from the memo instead of deciding again — a retried
 * pause still sends its poll (the service would answer "nothing changed" and the policy "already asked"), a retried
 * resume its unseen list, a retried delete its toast and poll. The memo holds codes, booleans and listing numbers.
 *
 * `superseded()` keeps a retry of an older row, its memo lost, from undoing a newer press on the same radar: the latest
 * row per user and radar is kept for as long as a retry can come, and a first run claims its row before it writes. A
 * press without a ledger row (none in production) decides every time and is never superseded.
 */
final class RadarRowMemo
{
    /** Longer than every retry of the job. */
    private const int ROW_SECONDS = 3600;

    /** @return array<string, mixed>|null */
    public static function get(BotContext $ctx): ?array
    {
        $memo = $ctx->ledgerRowId === null ? null : Cache::get(self::key($ctx));

        return is_array($memo) ? $memo : null;
    }

    /** @param  array<string, mixed>  $memo */
    public static function put(BotContext $ctx, array $memo): void
    {
        if ($ctx->ledgerRowId !== null) {
            Cache::put(self::key($ctx), $memo, self::ROW_SECONDS);
        }
    }

    public static function superseded(BotContext $ctx, string $radarId): bool
    {
        if ($ctx->ledgerRowId === null) {
            return false;
        }

        $key = self::latestKey($ctx->user->id, $radarId);
        $latest = Cache::get($key);

        if (is_int($latest) && $latest > $ctx->ledgerRowId) {
            return true;
        }

        Cache::put($key, $ctx->ledgerRowId, self::ROW_SECONDS);

        return false;
    }

    /** The cache key of the latest ledger row that pressed on the user's radar; WP-47's erasure forgets it. */
    public static function latestKey(int $userId, string $radarId): string
    {
        return 'bot:sb:latest:'.$userId.':'.$radarId;
    }

    private static function key(BotContext $ctx): string
    {
        return 'bot:sb:row:'.$ctx->ledgerRowId;
    }
}
