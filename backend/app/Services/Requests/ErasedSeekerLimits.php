<?php

namespace App\Services\Requests;

use App\Exceptions\Sources\SourceUnavailable;
use App\Models\ContactRequest;
use App\Models\ErasedSeekerLimit;
use App\Models\OwnerSeekerBlock;
use App\Models\User;
use App\Services\Privacy\SubjectKey;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * What still limits a seeker who erased his data and came back (WP-85, by the precedent of DEC-117 and DEC-125), so an
 * erasure is no way around a limit:
 *
 * - the requests he sent that Asia/Tashkent day count in `requests_day` until the day ends;
 * - the owners who closed their flats to him (`owner_seeker_blocks`, DEC-85) keep them closed for
 *   `erasure.seeker_block_days` days after the erasure, as long as DEC-125 keeps the number of their marks.
 *
 * `ErasureService` calls `keep()` in its transaction, before the rows themselves go. The rows (`erased_seeker_limits`)
 * hold the subject hash of the ledger, never the Telegram id, and are read by that hash at the moment of a request:
 * nothing is copied to the new account, so an end date holds without a job. A user without a Telegram id keeps nothing,
 * as no first contact can meet his hash.
 *
 * No limit lapses in silence: while `ERASURE_SUBJECT_KEY` is unusable (outside `local` and `testing`) the readers refuse
 * with `SourceUnavailable`, and each row names its key (`key_id`), so `UserResolver` reports rows another key made, whose
 * subjects can no longer be found.
 */
final class ErasedSeekerLimits
{
    /**
     * Keeps the seeker's limits of now under his hash; those of an earlier erasure that still count stay, the requests
     * of the day added up. An owner whose own erasure runs at the same time is waited for and left out.
     */
    public static function keep(User $seeker, string $hash, CarbonImmutable $now): void
    {
        $day = $now->setTimezone(RequestLimiter::TIMEZONE)->startOfDay();
        $requests = self::requestsOfDay($hash, $now)
            + ContactRequest::query()->where('seeker_id', $seeker->getKey())->where('created_at', '>=', $day->utc())->count();

        ErasedSeekerLimit::query()->where('subject_hash', $hash)->whereNull('owner_id')->delete();

        if ($requests > 0) {
            ErasedSeekerLimit::query()->create(['subject_hash' => $hash, 'key_id' => SubjectKey::keyId(), 'requests' => $requests, 'expires_at' => $day->addDay()->utc()]);
        }

        $blocking = OwnerSeekerBlock::query()->where('seeker_id', $seeker->getKey())->pluck('owner_id')->all();

        if ($blocking === []) {
            return;
        }

        $until = $now->addDays(max(1, Config::integer('erasure.seeker_block_days')))->utc();
        $owners = DB::table('users')->whereIn('id', $blocking)->orderBy('id')->lock('for key share')->pluck('id')->all();

        ErasedSeekerLimit::query()->upsert(
            array_map(fn (mixed $owner): array => ['subject_hash' => $hash, 'key_id' => SubjectKey::keyId(), 'owner_id' => $owner, 'expires_at' => $until, 'created_at' => $now->utc()], $owners),
            ['subject_hash', 'owner_id'],
            ['expires_at'],
        );
    }

    /** How many requests of the current Tashkent day an erasure of the seeker's Telegram account carried over. */
    public static function requestsToday(User $seeker, CarbonImmutable $now): int
    {
        $hash = self::hashOf($seeker);

        return $hash === null ? 0 : self::requestsOfDay($hash, $now);
    }

    /** Whether the owner closed his flats to the seeker: this account, or the one he erased. */
    public static function closedBy(int $ownerId, User $seeker): bool
    {
        if (OwnerSeekerBlock::query()->where('owner_id', $ownerId)->where('seeker_id', $seeker->getKey())->exists()) {
            return true;
        }

        $hash = self::hashOf($seeker);

        return $hash !== null
            && ErasedSeekerLimit::query()->where('subject_hash', $hash)->where('owner_id', $ownerId)->where('expires_at', '>', CarbonImmutable::now())->exists();
    }

    /** Whether limits that still count were kept under another key than this one: nobody meets them any more. */
    public static function keptUnderAnotherKey(string $keyId): bool
    {
        return ErasedSeekerLimit::query()->where('key_id', '!=', $keyId)->where('expires_at', '>', CarbonImmutable::now())->exists();
    }

    private static function requestsOfDay(string $hash, CarbonImmutable $now): int
    {
        return (int) ErasedSeekerLimit::query()->where('subject_hash', $hash)->whereNull('owner_id')->where('expires_at', '>', $now)->sum('requests');
    }

    /** The seeker's hash, `null` without a Telegram id; `SourceUnavailable` while the key is unusable. */
    private static function hashOf(User $seeker): ?string
    {
        return $seeker->telegram_user_id === null
            ? null
            : SubjectKey::tryHashTelegramId($seeker->telegram_user_id) ?? throw new SourceUnavailable;
    }
}
