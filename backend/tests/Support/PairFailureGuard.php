<?php

namespace Tests\Support;

use Closure;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use LogicException;

/**
 * The guard against swallowed pair failures (WP-46): `RadarMatcher` logs a pair that threw and goes on with the next,
 * so a test that asserts that a fan-out planned nothing would also pass when the pair threw. `install()` makes that log
 * line throw instead — the throw escapes the matcher's catch block, so the fan-out stops and the test fails — unless
 * `$allowed` answers true when the line is logged. `tests/Pest.php` installs it before every test of
 * `Feature/Delivery` and `Pgsql` (a test opts out with `$this->allowPairFailures = true`); a child process of the
 * pgsql group that fans out installs it itself. A test whose `Log::spy()` stands in for the logger logs no event, so
 * it asserts the error lines itself.
 */
final class PairFailureGuard
{
    /** The start of the matcher's line for a pair that threw. */
    public const string LINE = 'A radar pair failed';

    /** @param  (Closure(): bool)|null  $allowed */
    public static function install(?Closure $allowed = null): void
    {
        Event::listen(MessageLogged::class, function (MessageLogged $logged) use ($allowed): void {
            if ($logged->level === 'error' && str_starts_with($logged->message, self::LINE) && ! ($allowed !== null && $allowed())) {
                throw new LogicException('A radar pair failed where the test expects none: '.json_encode($logged->context));
            }
        });
    }
}
