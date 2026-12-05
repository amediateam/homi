<?php

namespace App\Services\Telegram;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What `/ping` shows an admin (WP-52, section 6): whether `select 1` answers and the PostGIS library version. Any
 * failure (a refused connection, a missing function) counts as "down" or "no version": a probe never throws. Not
 * final, so a test can stand in for the database; nothing it reads is logged.
 */
class PingProbe
{
    /** A version as `postgis_lib_version()` prints it (`3.5.2`); anything else is not shown. */
    private const string VERSION = '/^[0-9][0-9A-Za-z.\-]{0,31}$/D';

    public function database(): bool
    {
        try {
            return (int) DB::scalar('select 1') === 1;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * The PostGIS library version, or null when the database is not PostgreSQL or has no `postgis` extension. The
     * extension is looked up first, so no failing call can abort an open PostgreSQL transaction.
     */
    public function postgisVersion(): ?string
    {
        try {
            if (DB::getDriverName() !== 'pgsql' || DB::scalar("select count(*) from pg_extension where extname = 'postgis'") < 1) {
                return null;
            }

            $version = DB::scalar('select postgis_lib_version()');
        } catch (Throwable) {
            return null;
        }

        return is_string($version) && preg_match(self::VERSION, $version) === 1 ? $version : null;
    }
}
