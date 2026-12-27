<?php

namespace App\Http\Middleware;

use App\Exceptions\Intake\SourceInactive;
use App\Models\Source;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Symfony\Component\HttpFoundation\Response;

/**
 * The intake is for collectors (WP-102, ADR-0009): after authentication and the ability check, a token of anybody but a
 * `Source` answers `403 forbidden`, one of a switched-off source `403 source_inactive`, and a body above
 * `intake.max_body_bytes` `413 payload_too_large`.
 */
class EnsureIntakeSource
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $source = self::actor($request);

        if (! $source instanceof Source) {
            abort(403, 'This method is for collectors.');
        }

        if (! $source->is_active) {
            throw new SourceInactive;
        }

        if (strlen($request->getContent()) > Config::integer('intake.max_body_bytes')) {
            abort(413);
        }

        return $next($request);
    }

    /** Sanctum signs in a HOMI user or a collector's `Source`; `Request::user()` is typed as the user only. */
    private static function actor(Request $request): ?Model
    {
        return $request->user();
    }
}
