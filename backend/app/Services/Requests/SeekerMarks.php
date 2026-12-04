<?php

namespace App\Services\Requests;

use App\Models\ErasureRequest;
use App\Models\OwnerSeekerBlock;
use App\Models\User;
use App\Services\Privacy\SubjectKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

/**
 * The owners' realtor and late marks of a seeker as the several-owners warning counts them (WP-85, DEC-85): the marks
 * of the last `owner.requests.agent_alert.days` days, his own (`owner_seeker_blocks`, one per owner) and, since DEC-125,
 * those an erasure of his Telegram account carried over — the ledger row's `seeker_marks`, the Unix times of the marks
 * of the window at the erasure, no owner, at most `MAX_CARRIED` of the newest. An owner who marked the account before
 * its erasure and marks the new one again counts twice.
 */
final class SeekerMarks
{
    public const int MAX_CARRIED = 50;

    /** The start of the warning's window. */
    public static function windowStart(CarbonImmutable $now): CarbonImmutable
    {
        return $now->subDays(max(1, Config::integer('owner.requests.agent_alert.days')));
    }

    /**
     * The times of the seeker's own marks within the window, oldest first.
     *
     * @return list<int>
     */
    public static function live(int $seekerId, CarbonImmutable $now): array
    {
        $times = OwnerSeekerBlock::query()
            ->where('seeker_id', $seekerId)
            ->where('created_at', '>', self::windowStart($now))
            ->orderBy('created_at')
            ->pluck('created_at')
            ->map(fn (mixed $at): int => CarbonImmutable::parse($at)->getTimestamp())
            ->all();

        return array_values($times);
    }

    /**
     * The marks an erasure keeps: the lists joined (each mark is another owner's), those within the window, oldest first,
     * at most `MAX_CARRIED` of the newest.
     *
     * @param  list<int>  ...$lists
     * @return list<int>
     */
    public static function keep(CarbonImmutable $now, array ...$lists): array
    {
        $start = self::windowStart($now)->getTimestamp();
        $marks = array_values(array_filter(array_merge(...$lists), fn (int $at): bool => $at > $start));
        sort($marks);

        return array_slice($marks, -self::MAX_CARRIED);
    }

    /** How many marks within the window an erasure of the seeker's Telegram account carried over; 0 when none or unknown. */
    public static function carried(int $seekerId, CarbonImmutable $now): int
    {
        $telegramId = User::query()->whereKey($seekerId)->value('telegram_user_id');
        $hash = is_int($telegramId) ? SubjectKey::tryHashTelegramId($telegramId) : null;

        if ($hash === null) {
            return 0;
        }

        $marks = ErasureRequest::query()->where('subject_hash', $hash)->value('seeker_marks');

        return is_array($marks) ? count(self::keep($now, array_values(array_filter($marks, is_int(...))))) : 0;
    }
}
