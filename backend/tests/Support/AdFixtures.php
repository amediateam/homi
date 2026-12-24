<?php

namespace Tests\Support;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PDOException;
use Throwable;

/**
 * The Meta ads of the tests (WP-63, WP-70): the switch with synthetic keys, the log lines as the application wrote them
 * (before `RedactSecrets` cleans them) and a failed query on a table. Nothing here may reach Meta.
 */
final class AdFixtures
{
    /** The campaign of `AdClickFactory`. */
    public const string CAMPAIGN = 'test_campaign';

    public const string BOT = 'homi_test_bot';

    public const string PIXEL = '1000000000000001';

    /** Turns Meta ads on with one campaign and refuses every request no test has faked. */
    public static function on(): void
    {
        Http::preventStrayRequests();
        config([
            'brand.bot_username' => self::BOT,
            'meta_ads.enabled' => true,
            'meta_ads.pixel_id' => self::PIXEL,
            'meta_ads.access_token' => self::accessToken(),
            'meta_ads.graph_version' => 'v27.0',
            'meta_ads.test_event_code' => null,
            'meta_ads.campaigns' => [self::CAMPAIGN, 'winter_2026'],
        ]);
    }

    /** A synthetic access token, built here so that the source holds no token's shape. */
    public static function accessToken(): string
    {
        return 'synthetic'.str_repeat('Ab1', 10);
    }

    /**
     * Collects the log lines written from now on, as `[level, message, context]` without the request id.
     *
     * @return \ArrayObject<int, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public static function logged(): \ArrayObject
    {
        $lines = new \ArrayObject;
        Event::listen(MessageLogged::class, function (MessageLogged $line) use ($lines): void {
            $lines[] = [$line->level, $line->message, array_diff_key($line->context, ['request_id' => true])];
        });

        return $lines;
    }

    /**
     * The lines whose message starts with `ads.`.
     *
     * @param  \ArrayObject<int, array{0: string, 1: string, 2: array<string, mixed>}>  $lines
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public static function adLines(\ArrayObject $lines): array
    {
        return array_values(array_filter($lines->getArrayCopy(), fn (array $line): bool => str_starts_with($line[1], 'ads.')));
    }

    /**
     * The lines as text; an exception as a log formatter writes it, with its message, its trace and its context.
     *
     * @param  \ArrayObject<int, array{0: string, 1: string, 2: array<string, mixed>}>  $lines
     */
    public static function text(\ArrayObject $lines): string
    {
        return implode("\n", array_map(fn (array $line): string => $line[1]."\n".NoTrace::text(array_map(
            fn (mixed $value): mixed => $value instanceof Throwable ? (string) $value : $value,
            $line[2],
        )), $lines->getArrayCopy()));
    }

    /**
     * Makes every statement that starts with the given SQL fail before it runs, as the database would: the message
     * holds the bindings. Thrown before the statement, so a PostgreSQL transaction of the test is not aborted.
     *
     * @return Closure(): int how many statements failed
     */
    public static function failQueries(string $prefix): Closure
    {
        $failed = 0;
        DB::connection()->beforeExecuting(function (string $sql, array $bindings) use ($prefix, &$failed): void {
            if (str_starts_with($sql, $prefix)) {
                $failed++;
                $pdo = new PDOException('SQLSTATE[HY000]: simulated failure');
                $pdo->errorInfo = ['HY000', 1, 'simulated failure'];

                throw new QueryException('testing', $sql, $bindings, $pdo);
            }
        });

        return function () use (&$failed): int {
            return $failed;
        };
    }
}
