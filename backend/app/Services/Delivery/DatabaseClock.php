<?php

namespace App\Services\Delivery;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * The database's clock (WP-46; task `KV-BE-110`, "clock skew between workers"): `radar:release` asks the outbox for the
 * users with something due by this clock, not the worker's, so two workers whose clocks drift agree on what is due.
 * One `SELECT CURRENT_TIMESTAMP`, which both PostgreSQL (`timestamptz`, rendered with the session's offset; the
 * connection's zone is UTC) and SQLite (UTC text without an offset) answer; read as UTC when it carries no offset. It
 * is the database's own time, so Carbon's frozen clock of a test does not move it.
 */
final readonly class DatabaseClock
{
    public function now(): CarbonImmutable
    {
        $row = DB::selectOne('select CURRENT_TIMESTAMP as now');
        $value = is_object($row) ? ($row->now ?? null) : null;

        if (! is_string($value) || $value === '') {
            throw new UnexpectedValueException('The database did not tell its time.');
        }

        return CarbonImmutable::parse($value, 'UTC')->utc();
    }
}
