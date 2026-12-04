<?php

namespace App\Http\Middleware;

use App\Exceptions\Owner\OwnerCabinetDisabled;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Symfony\Component\HttpFoundation\Response;

/**
 * The switch of the owner cabinet (DEC-81), the twin of `EnsureRadarsEnabled`: on the routes that change a listing's
 * content or create one, while `config('owner.enabled')` is false they answer `403 owner_disabled` after
 * authentication and before validation or any lookup. Reads, the ways down (pause, let, remove, delete a draft) and
 * the answers to requests stay open. With the parameter `allowlist` (the create, phone-request and publish routes,
 * WP-84, DEC-88) a caller whose `telegram_user_id` is not in a non-empty `owner.allowed_ids` answers the same
 * `403 owner_disabled`: the staging run's staff accounts before the legal gate.
 */
class EnsureOwnerCabinetEnabled
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        if (! Config::boolean('owner.enabled') || ($mode === 'allowlist' && ! self::allowed($request->user()))) {
            throw new OwnerCabinetDisabled;
        }

        return $next($request);
    }

    /** Whether the caller may create and publish: anyone while `owner.allowed_ids` is empty, else the ids listed. */
    private static function allowed(mixed $user): bool
    {
        $ids = Config::array('owner.allowed_ids');

        return $ids === [] || ($user instanceof User && $user->telegram_user_id !== null && in_array((int) $user->telegram_user_id, $ids, true));
    }
}
