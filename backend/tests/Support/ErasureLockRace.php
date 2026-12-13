<?php

namespace Tests\Support;

use App\Models\User;
use App\Services\Privacy\ErasureService;
use App\Services\Telegram\Metrics\BotMetrics;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class ErasureLockRace
{
    public static function erase(int $userId, string $ready, string $other, bool $purge = false): array
    {
        self::prepare();
        $attempts = 0;

        DB::connection()->beforeExecuting(static function (string $sql) use (&$attempts, $ready, $purge): void {
            if (str_contains($sql, 'from "radar_outbox"') && str_contains($sql, 'for update')) {
                $attempts++;
            }

            if ($purge && str_contains($sql, 'from "owner_listings"') && str_contains($sql, 'for update')) {
                touch($ready);
            }
        });

        // The previous order acquires each owner's subset before its seeker's subset or its listings.
        DB::listen(static function (QueryExecuted $query) use ($ready, $other): void {
            if (str_contains($query->sql, 'from "contact_requests" where "owner_id" = ? order by')
                && str_contains($query->sql, 'for update')) {
                touch($ready);
                self::await($other);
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

    public static function purge(string $ready, string $other): int|string
    {
        self::prepare();
        self::await($other);

        DB::connection()->beforeExecuting(static function (string $sql) use ($ready): void {
            if (str_contains($sql, 'from "contact_requests"') && str_contains($sql, 'for update')) {
                touch($ready);
            }
        });

        try {
            return Artisan::call('owner:purge');
        } catch (Throwable $failure) {
            return $failure::class.': '.$failure->getCode();
        }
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
        Storage::fake('erasure-ledger');
        Storage::fake('tmp');
    }
}
