<?php

namespace App\Services\Requests;

use App\Models\ContactRequest;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;

/**
 * `owner.response_minutes` of a native card (WP-85): the median of `answered_at − created_at`, in whole minutes, over
 * the owner's last `owner.requests.response_sample` answered requests (`give`, `decline`, `reason_agent`); `null` below
 * `response_minimum` of them. Cached per owner for `response_cache_minutes` (`requests:response:<user id>`, forgotten
 * by an erasure). WP-86's presenter reads it; its display in hours and days is WP-83's.
 */
final class ResponseTime
{
    public static function key(int $ownerId): string
    {
        return 'requests:response:'.$ownerId;
    }

    public function forOwner(User $owner): ?int
    {
        return $this->forOwnerId((int) $owner->getKey());
    }

    /** `forOwner()` by the account's id, for a reader that holds only the listing (WP-86's native card). */
    public function forOwnerId(int $id): ?int
    {
        /** @var array{m: int|null} $cached */
        $cached = Cache::remember(self::key($id), max(1, Config::integer('owner.requests.response_cache_minutes')) * 60, fn (): array => ['m' => self::median($id)]);

        return $cached['m'];
    }

    private static function median(int $ownerId): ?int
    {
        $minutes = ContactRequest::query()
            ->where('owner_id', $ownerId)
            ->whereNotNull('answered_at')
            ->orderByDesc('answered_at')
            ->limit(max(1, Config::integer('owner.requests.response_sample')))
            ->get(['created_at', 'answered_at'])
            ->map(fn (ContactRequest $request): int => max(0, intdiv((int) $request->answered_at?->getTimestamp() - $request->created_at->getTimestamp(), 60)))
            ->sort()
            ->values()
            ->all();
        $count = count($minutes);

        if ($count < max(1, Config::integer('owner.requests.response_minimum'))) {
            return null;
        }

        $middle = intdiv($count, 2);

        return $count % 2 === 1 ? $minutes[$middle] : intdiv($minutes[$middle - 1] + $minutes[$middle], 2);
    }
}
