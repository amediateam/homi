<?php

namespace App\Telegram\Updates;

use App\Enums\Telegram\LimitVerdict;
use App\Enums\Telegram\UpdateKind;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The per-user limits of the bot (WP-51, SEC-REQ-010; `config('bot.limits')`): `RateLimiter` counters keyed
 * `bot:{user id}:{class}` in fixed windows (a later hit never extends a window).
 *
 * - Every update counts towards `all` (a minute); from its `silent_after_per_minute`-th (100) the update is dropped
 *   without any call. This stricter check comes first.
 * - Then its class: `free_text` (texts, an hour, 30), `voice` (an hour, 10), `interactive` (everything else: commands,
 *   callbacks, contacts, other messages; a minute, 30). Over it the update is dropped; the first drop of the class's
 *   window carries the `slow_down` notice, the later ones do not.
 *
 * An update is counted once: the verdict is kept per ledger row for an hour, so a retry of the job (WP-50) reads it
 * instead of counting again. Keys hold the internal user id only. A limit that cannot be read is its default.
 */
final class UpdateLimits
{
    private const array DEFAULTS = [
        'interactive_per_minute' => 30,
        'free_text_per_hour' => 30,
        'voice_per_hour' => 10,
        'silent_after_per_minute' => 100,
    ];

    public function check(User $user, UpdateKind $kind, int $ledgerRowId): LimitVerdict
    {
        $memo = 'bot:limits:row:'.$ledgerRowId;
        $kept = Cache::get($memo);

        if (is_string($kept) && ($verdict = LimitVerdict::tryFrom($kept)) !== null) {
            return $verdict;
        }

        $verdict = $this->count($user, $kind);
        Cache::put($memo, $verdict->value, 3600);

        return $verdict;
    }

    private function count(User $user, UpdateKind $kind): LimitVerdict
    {
        if (RateLimiter::hit("bot:{$user->id}:all", 60) >= $this->limit('silent_after_per_minute')) {
            return LimitVerdict::Silent;
        }

        [$class, $limit, $window] = match ($kind) {
            UpdateKind::Text => ['free_text', $this->limit('free_text_per_hour'), 3600],
            UpdateKind::Voice => ['voice', $this->limit('voice_per_hour'), 3600],
            default => ['interactive', $this->limit('interactive_per_minute'), 60],
        };
        $key = "bot:{$user->id}:{$class}";

        if (RateLimiter::hit($key, $window) <= $limit) {
            return LimitVerdict::Pass;
        }

        return Cache::add($key.':noticed', 1, max(1, RateLimiter::availableIn($key)))
            ? LimitVerdict::DropWithNotice
            : LimitVerdict::Drop;
    }

    /** @param  key-of<self::DEFAULTS>  $name */
    private function limit(string $name): int
    {
        $value = Config::get('bot.limits.'.$name);

        return match (true) {
            is_int($value) && $value > 0 => $value,
            is_string($value) && ctype_digit(trim($value)) && (int) trim($value) > 0 => (int) trim($value),
            default => self::DEFAULTS[$name],
        };
    }
}
