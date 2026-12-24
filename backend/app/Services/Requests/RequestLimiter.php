<?php

namespace App\Services\Requests;

use App\Exceptions\Requests\RequestLimitReached;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\ContactRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A seeker's request limits (WP-85, "Limits"; BR-API-185), tested in this order, the first that applies refused as
 * `429 rate_limited` with its `reason` and `Retry-After`:
 *
 * - `requests_fast`: `owner.limits.requests.burst` requests within the last `pause_minutes` — until the oldest of them
 *   is `pause_minutes` old;
 * - `requests_day`: `day` requests since the start of the Asia/Tashkent day, those of an account the seeker erased that
 *   day included (`ErasedSeekerLimits`) — until the next Tashkent midnight;
 * - `requests_week`: `week` requests in the last 7 × 24 hours — until the oldest of them leaves the window.
 *
 * The counts come from `contact_requests` (the `created_at` of the seeker's rows of the last seven days, through the
 * index (`seeker_id`, `created_at`)), so a flushed or evicted cache never resets a day or a week; WP-87's relayed
 * requests live in the same table and count alike. The cache only memoises those times, one entry per seeker
 * (`requests:<user id>`) read and filled under `Cache::lock`; `hit()` forgets it after a new row. `ContactRequestService`
 * checks once with the memo and once more, fresh, inside its lock before it writes. A database or cache that cannot
 * answer fails closed (`503 source_unavailable`), with a warning at most once a minute.
 */
final class RequestLimiter
{
    public const string TIMEZONE = 'Asia/Tashkent';

    private const int MEMO_SECONDS = 3600;

    private const int LOCK_SECONDS = 5;

    private const int LOCK_WAIT_SECONDS = 2;

    public static function key(User $seeker): string
    {
        return 'requests:'.$seeker->getKey();
    }

    /**
     * Refuses with `RequestLimitReached` at the first rule that applies, and with `SourceUnavailable` when the counts
     * cannot be read.
     *
     * @param  bool  $fresh  read the table, not the memo (inside the writer's lock)
     */
    public function check(User $seeker, bool $fresh = false): void
    {
        try {
            $times = $fresh ? $this->read($seeker) : $this->memo($seeker);
            $carried = ErasedSeekerLimits::requestsToday($seeker, CarbonImmutable::now());
        } catch (Throwable $failure) {
            $this->failed($failure);

            throw new SourceUnavailable;
        }

        $now = CarbonImmutable::now();
        $pause = max(1, Config::integer('owner.limits.requests.pause_minutes'));
        $recent = array_values(array_filter($times, fn (int $at): bool => $at > $now->subMinutes($pause)->getTimestamp()));

        if (count($recent) >= max(1, Config::integer('owner.limits.requests.burst'))) {
            throw new RequestLimitReached('requests_fast', self::after($now, min($recent) + $pause * 60));
        }

        $midnight = $now->setTimezone(self::TIMEZONE)->startOfDay();
        $today = array_filter($times, fn (int $at): bool => $at >= $midnight->getTimestamp());

        if (count($today) + $carried >= max(1, Config::integer('owner.limits.requests.day'))) {
            throw new RequestLimitReached('requests_day', self::after($now, $midnight->addDay()->getTimestamp()));
        }

        $week = array_values(array_filter($times, fn (int $at): bool => $at > $now->subDays(7)->getTimestamp()));

        if (count($week) >= max(1, Config::integer('owner.limits.requests.week'))) {
            throw new RequestLimitReached('requests_week', self::after($now, min($week) + 7 * 86400));
        }
    }

    /** A new request of the seeker was written: the memo is read again from the table. */
    public function hit(User $seeker): void
    {
        try {
            Cache::forget(self::key($seeker));
        } catch (Throwable $failure) {
            $this->failed($failure);
        }
    }

    /** @return list<int> the Unix times of the seeker's requests of the last seven days, memoised */
    private function memo(User $seeker): array
    {
        $key = self::key($seeker);

        /** @var list<int> $times */
        $times = Cache::lock("{$key}:lock", self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, function () use ($key, $seeker): array {
            $memo = Cache::get($key);

            if (is_array($memo) && array_is_list($memo) && array_filter($memo, is_int(...)) === $memo) {
                return $memo;
            }

            $times = $this->read($seeker);
            Cache::put($key, $times, self::MEMO_SECONDS);

            return $times;
        });

        return $times;
    }

    /** @return list<int> */
    private function read(User $seeker): array
    {
        return array_values(ContactRequest::query()
            ->where('seeker_id', $seeker->getKey())
            ->where('created_at', '>', CarbonImmutable::now()->subDays(7))
            ->pluck('created_at')
            ->map(fn (mixed $at): int => CarbonImmutable::parse($at)->getTimestamp())
            ->all());
    }

    /** Seconds from now until `$at`, at least one. */
    private static function after(CarbonImmutable $now, int $at): int
    {
        return max(1, $at - $now->getTimestamp());
    }

    /**
     * One warning a minute: through the cache, or — when the cache itself is what fails — through this process's own
     * clock, so a store that is down does not log every request.
     */
    private function failed(Throwable $failure): void
    {
        static $lastLocal = 0;

        try {
            $warn = Cache::add('requests:once:store_failed', 1, 60);
        } catch (Throwable) {
            $warn = time() - $lastLocal >= 60;
        }

        if ($warn) {
            $lastLocal = time();
        }

        if ($warn) {
            Log::warning('The request limits cannot be read: requests are refused.', ['failure' => class_basename($failure)]);
        }
    }
}
