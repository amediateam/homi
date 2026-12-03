<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Analytics\ActionChannel;
use App\Exceptions\Identity\InitDataExpired;
use App\Exceptions\Identity\InvalidInitData;
use App\Http\Requests\Api\V1\StoreNoAccessRequest;
use App\Models\User;
use App\Services\Access\AccessGate;
use App\Services\Access\RateLimits;
use App\Services\Analytics\ActionLogger;
use App\Services\Identity\TelegramInitDataVerifier;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;

/**
 * `POST /no-access` (WP-90, DEC-118): the no-access screen reports its show and each of its buttons. A refused sign-in
 * issues no token, so the report carries the launch value instead and needs none (a bearer token is ignored). The route
 * counts per client address (`v1-no-access`); here, in this order:
 *
 * 1. `TelegramInitDataVerifier` checks the value as the sign-in does (`401 invalid_init_data` or `401 auth_expired`);
 *    the sign-in's exchange counter is not moved;
 * 2. the user is found by the verified Telegram id; none is created — the screen shows only after a refused sign-in,
 *    which creates the user — so an unknown one is answered `204` and nothing is written;
 * 3. one user reports at most `rate_limits.no_access.per_user` times a minute, counted by the internal user id; the
 *    excess is answered `204` and dropped, as the events';
 * 4. a user whom the gate grants (`AccessGate::peek()`, which takes no seat and leaves the cached decision alone) is
 *    answered `204` and nothing is written, so a granted user cannot file reports with a reason of his choosing;
 * 5. `ActionLogger` writes the event `no_access` (server-only in the catalogue) with `action`, `reason` and `source`.
 *
 * Every other answer is `204` with no body. The launch value is a `SensitiveParameter` of the verifier and is never
 * logged; Telescope hides `init_data` (WP-40).
 */
class NoAccessController extends ApiController
{
    /**
     * @throws InvalidInitData
     * @throws InitDataExpired
     */
    public function __invoke(StoreNoAccessRequest $request, TelegramInitDataVerifier $verifier, AccessGate $gate, ActionLogger $logger): Response
    {
        $launch = $verifier->verify($request->initData());
        $user = User::query()->where('telegram_user_id', $launch->telegramUserId)->first();

        if ($user === null || ! self::countUser($user) || $gate->peek($user)->granted()) {
            return $this->noContent();
        }

        $logger->record($user, ActionChannel::App, 'no_access', $request->report());

        return $this->noContent();
    }

    /** Counts one report of the user; false once the user has used up the minute's reports. */
    private static function countUser(User $user): bool
    {
        $key = 'no-access:user:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, RateLimits::value('no_access.per_user'))) {
            return false;
        }

        RateLimiter::hit($key, 60);

        return true;
    }
}
