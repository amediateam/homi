<?php

namespace App\Services\Owner;

use App\Exceptions\Owner\PersonalDataWriteFailed;
use Closure;
use Illuminate\Database\QueryException;
use Throwable;

/**
 * The exception mapping of the owner cabinet's tables (WP-84, "Leak protections"; DEC-72, SEC-REQ-051). A failed query
 * carries its bindings in its message — an owner's number, the true point, a request's text — so a `QueryException`
 * whose SQL names one of `TABLES` becomes `PersonalDataWriteFailed`, which carries the SQL with its placeholders and
 * the SQLSTATE only.
 *
 * `bootstrap/app.php` maps every report and every rendered answer through `map()`. A queued job's `failed_jobs` row
 * records the job's own exception before the handler sees it, so the cabinet's writes and jobs also run through
 * `run()`, which rethrows the mapped exception at the write. `run()` maps every failed query inside it, whatever
 * table it names: a write of the cabinet may join or touch other tables with the same values. Run it outside a
 * `DB::transaction()` that retries, so that the retries still see the original exception.
 */
final class PersonalWrites
{
    /**
     * The tables whose failed queries are mapped (WP-85 adds `contact_requests`), and whose queries Telescope never
     * keeps; `geo_boundaries` because its lookups bind the owner's true point, `telegram_updates` (WP-50) because its
     * queries bind the chat id, which in a private chat is the user's Telegram id; `ad_clicks` (WP-63) because its
     * queries bind the ad's tag, the address, the browser and the token of a click; `channel_listings` and its photos
     * (WP-103) because their queries bind the author's key and username, the landmark and the collector's addresses.
     */
    public const array TABLES = ['owner_listings', 'owner_check_results', 'contact_requests', 'owner_seeker_blocks', 'request_blocks', 'geo_boundaries', 'telegram_updates', 'bot_notices', 'support_threads', 'support_relays', 'support_operators', 'ad_clicks', 'channel_listings', 'channel_listing_photos', 'channel_phone_denials'];

    /**
     * Runs a write of the cabinet; a failed query inside it is rethrown as `PersonalDataWriteFailed`.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public static function run(Closure $write): mixed
    {
        try {
            return $write();
        } catch (QueryException $e) {
            throw PersonalDataWriteFailed::from($e);
        }
    }

    /** The exception to report and render instead of `$e`: mapped when it is a failed query on a cabinet table. */
    public static function map(Throwable $e): Throwable
    {
        return $e instanceof QueryException && self::names($e->getSql()) ? PersonalDataWriteFailed::from($e) : $e;
    }

    /** Whether a statement names one of the cabinet's tables, quoted or not, in any case. */
    public static function names(string $sql): bool
    {
        return preg_match('/(?<![A-Za-z0-9_])(?:'.implode('|', self::TABLES).')(?![A-Za-z0-9_])/i', $sql) === 1;
    }
}
