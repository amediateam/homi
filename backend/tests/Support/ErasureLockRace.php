<?php

namespace Tests\Support;

use App\Models\User;
use App\Services\Privacy\ErasureService;
use App\Services\Telegram\Metrics\BotMetrics;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class ErasureLockRace
{
    /** @return array{string, int, array<string, int|float>} */
    public static function erase(int $userId, string $ready, string $other, ?string $purge = null): array
    {
        self::prepare();
        $attempts = 0;
        $listingFirst = false;
        $requestsStarted = false;
        $requestsLocked = false;
        $markStarted = false;

        DB::connection()->beforeExecuting(static function (string $sql) use ($ready, $other, $purge, &$attempts, &$listingFirst, &$requestsStarted, &$markStarted): void {
            if (self::locks($sql, 'radar_outbox')) {
                $attempts++;
            }

            if ($purge === 'voted' && ! $markStarted && str_contains($sql, '"listing_marks"')) {
                $markStarted = true;
                touch($ready);
                self::await($other);
            }

            if (! $requestsStarted && self::locks($sql, 'owner_listings')) {
                $listingFirst = true;
                if ($purge === 'owned') {
                    // Purge holds the listing at its first request lock. Let it proceed before waiting on the listing.
                    touch($ready);
                    self::await($other);
                }
            }

            if (! $requestsStarted && self::locks($sql, 'contact_requests')) {
                $requestsStarted = true;
                if ($purge === null || $purge === 'operator') {
                    touch($ready);
                    self::await($other);
                } elseif ($purge === 'owned' && ! $listingFirst) {
                    self::await($other);
                }
            }
        });

        DB::listen(static function (QueryExecuted $query) use ($ready, $other, $purge, &$listingFirst, &$requestsLocked): void {
            if ($purge === 'voted' && self::locks($query->sql, 'listing_marks')) {
                touch($ready.'-locked');
            }

            if (! $requestsLocked && self::locks($query->sql, 'contact_requests')) {
                $requestsLocked = true;
                if ($purge === null && ! $listingFirst) {
                    // Under the older split query, each erasure holds its own request subset before seeking the other.
                    touch($ready.'-locked');
                    self::await($other.'-locked');
                } elseif ($purge === 'owned' && ! $listingFirst) {
                    touch($ready);
                }
            }
        });

        try {
            app(ErasureService::class)->erase(User::query()->findOrFail($userId), 'bot');
            $result = 'erased';
        } catch (Throwable $failure) {
            $result = $failure::class.': '.$failure->getCode();
        }

        return [$result, $attempts, app(BotMetrics::class)->read('erasure_transaction_retries_total')];
    }

    /**
     * An erasure in a set order (`ErasedLimitRaceTest`): with `$after` it starts once that flag is up; with `$holding`
     * it raises the flag when the statement that contains `$at` has run, and holds its transaction open for a moment.
     *
     * @return array{string, int} `erased` or the failure, and the transaction's attempts
     */
    public static function inOrder(int $userId, ?string $after = null, ?string $holding = null, string $at = ''): array
    {
        self::prepare();
        $attempts = 0;
        $held = false;

        DB::listen(static function (QueryExecuted $query) use ($holding, $at, &$attempts, &$held): void {
            if (self::locks($query->sql, 'radar_outbox')) {
                $attempts++;
            }

            if ($holding !== null && ! $held && str_contains($query->sql, $at)) {
                $held = true;
                touch($holding);
                usleep(700_000);
            }
        });

        try {
            if ($after !== null) {
                self::await($after);
            }

            app(ErasureService::class)->erase(User::query()->findOrFail($userId), 'bot');

            return ['erased', $attempts];
        } catch (Throwable $failure) {
            return [$failure::class.': '.$failure->getCode(), $attempts];
        }
    }

    /** @return array{int|string, int} */
    public static function purge(string $ready, string $other, bool $voted = false): array
    {
        self::prepare();
        $attempts = 0;
        $requestsStarted = false;

        // One purge transaction per listing: a retry begins it again (`OwnerPhotoService::forget()` locks the row twice).
        Event::listen(TransactionBeginning::class, static function () use (&$attempts): void {
            $attempts++;
        });

        DB::connection()->beforeExecuting(static function (string $sql) use ($ready, $other, $voted, &$requestsStarted): void {
            if (! $requestsStarted && self::locks($sql, 'contact_requests')) {
                $requestsStarted = true;
                touch($ready);
                self::await($other);
            }

            if ($voted && $requestsStarted && str_starts_with($sql, 'insert into "listing_marks"')) {
                // A late mark write races with the erasure, which already holds the mark for its vote recount.
                self::await($other.'-locked');
            }
        });

        try {
            $result = Artisan::call('owner:purge');
        } catch (Throwable $failure) {
            $result = $failure::class.': '.$failure->getCode();
        }

        return [$result, $attempts];
    }

    private static function locks(string $sql, string $table): bool
    {
        return str_contains($sql, 'from "'.$table.'"') && str_contains($sql, 'for update');
    }

    private static function await(string $path): void
    {
        $deadline = microtime(true) + 10;

        while (! is_file($path)) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('The other erasure transaction did not reach the rendezvous.');
            }
            usleep(10_000);
            clearstatcache(true, $path);
        }
    }

    private static function prepare(): void
    {
        config([
            'erasure.subject_key' => ErasureFixtures::KEY,
            'erasure.ledger_disk' => 'erasure-ledger',
            'erasure.transaction_attempts' => 3,
            'telegram.metrics.driver' => 'array',
        ]);
        Queue::fake();
        // Both processes share the fake disks: a fake() of one would empty the other's directory mid-run.
        Storage::persistentFake('erasure-ledger');
        Storage::persistentFake('tmp');
    }
}
