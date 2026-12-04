<?php

namespace App\Services\Requests;

use App\Models\ErasureRequest;
use App\Models\OwnerSeekerBlock;
use App\Models\User;
use App\Services\Privacy\SubjectKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

/**
 * The owners' realtor and late marks of a seeker as the several-owners warning counts them (WP-85, DEC-85): the owners
 * who marked him within the last `owner.requests.agent_alert.days` days (`owner_seeker_blocks`, one per owner) and,
 * since DEC-125, the number an erasure of his Telegram account carried over — the ledger row's `seeker_marks`, a number
 * without owners or times, at most `MAX_CARRIED`. A carried number counts while its erasure is within the window: its
 * marks were all made before the erasure, so it counts no longer than they would, at most one window longer. An owner
 * who marked the account before its erasure and marks the new one again counts twice.
 */
final class SeekerMarks
{
    public const int MAX_CARRIED = 50;

    /** The start of the warning's window. */
    public static function windowStart(CarbonImmutable $now): CarbonImmutable
    {
        return $now->subDays(max(1, Config::integer('owner.requests.agent_alert.days')));
    }

    /** How many owners marked the seeker within the window. */
    public static function live(int $seekerId, CarbonImmutable $now): int
    {
        return OwnerSeekerBlock::query()
            ->where('seeker_id', $seekerId)
            ->where('created_at', '>', self::windowStart($now))
            ->count();
    }

    /** Whether a number an erasure at `$erasedAt` carried still counts. */
    public static function stillCounts(?CarbonImmutable $erasedAt, CarbonImmutable $now): bool
    {
        return $erasedAt !== null && $erasedAt->greaterThan(self::windowStart($now));
    }

    /**
     * The number an erasure keeps: the seeker's own marks of the window, and the number an earlier erasure carried
     * while it still counts, at most `MAX_CARRIED`.
     */
    public static function keep(int $live, ?int $earlier, ?CarbonImmutable $earlierErasedAt, CarbonImmutable $now): int
    {
        $carried = self::stillCounts($earlierErasedAt, $now) ? max(0, $earlier ?? 0) : 0;

        return min(self::MAX_CARRIED, max(0, $live) + $carried);
    }

    /** How many marks an erasure of the seeker's Telegram account carried over and still count; 0 when none or unknown. */
    public static function carried(int $seekerId, CarbonImmutable $now): int
    {
        $telegramId = User::query()->whereKey($seekerId)->value('telegram_user_id');
        $hash = is_int($telegramId) ? SubjectKey::tryHashTelegramId($telegramId) : null;
        $row = $hash === null ? null : ErasureRequest::query()->where('subject_hash', $hash)->first(['seeker_marks', 'db_erased_at']);

        return $row !== null && self::stillCounts($row->db_erased_at, $now) ? min(self::MAX_CARRIED, max(0, $row->seeker_marks ?? 0)) : 0;
    }
}
