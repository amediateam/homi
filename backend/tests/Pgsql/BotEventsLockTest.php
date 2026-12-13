<?php

use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\ActionLogEntry;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Privacy\ErasureService;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Analytics\BotEvents;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Bot\ActionLogTestDatabase;
use Tests\Support\ErasureFixtures;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

beforeEach(function (): void {
    $this->rendezvous = sys_get_temp_dir().'/homi-bot-log-'.bin2hex(random_bytes(12));
    File::makeDirectory($this->rendezvous);
});

afterEach(function (): void {
    if (isset($this->rendezvous)) {
        File::deleteDirectory($this->rendezvous);
    }
});

it('bounds the action-log lock wait and still seals the update', function (): void {
    Queue::fake([ProcessTelegramUpdateJob::class]);
    $factory = new UpdateFactory;
    $id = $factory->known()->id;
    $update = $factory->command('/help');
    $factory->post($update)->assertOk();
    $updateId = $update['update_id'];
    $botId = (int) TelegramUpdate::query()->where('update_id', $updateId)->sole()->bot_id;
    $dir = $this->rendezvous;

    [, [$elapsed, $counter, $replies]] = concurrently([
        static function () use ($dir, $id): void {
            ActionLogTestDatabase::await($dir.'/reply');
            DB::transaction(static function () use ($dir, $id): void {
                User::query()->whereKey($id)->lockForUpdate()->firstOrFail();
                touch($dir.'/locked');
                ActionLogTestDatabase::await($dir.'/done');
            });
        },
        static function () use ($dir, $botId, $updateId): array {
            config(['telegram.metrics.driver' => 'array']);
            Http::preventStrayRequests();
            $api = FakeBotApi::install();
            $lockStart = null;
            $api->during('sendMessage', static function () use ($dir, &$lockStart): void {
                touch($dir.'/reply');
                ActionLogTestDatabase::await($dir.'/locked');
                $lockStart = microtime(true);
            });

            try {
                app()->call([new ProcessTelegramUpdateJob($botId, $updateId), 'handle']);

                return [$lockStart === null ? 0 : microtime(true) - $lockStart, app(BotMetrics::class)->read('bot_events_write_failed_total'), $api->methods()];
            } finally {
                touch($dir.'/done');
            }
        },
    ]);

    expect($elapsed)->toBeGreaterThan(1.5)->toBeLessThan(5.0)
        ->and($replies)->toBe(['sendMessage'])
        ->and($counter)->toBe(['_' => 1])
        ->and(TelegramUpdate::query()->where('update_id', $updateId)->sole()->status)->toBe(TelegramUpdateStatus::Done)
        ->and(ActionLogEntry::query()->where('user_id', $id)->exists())->toBeFalse();
});

it('does not wait for an ordinary update of the user row (FOR KEY SHARE, not FOR SHARE)', function (): void {
    Queue::fake([ProcessTelegramUpdateJob::class]);
    $factory = new UpdateFactory;
    $id = $factory->known()->id;
    $update = $factory->command('/help');
    $factory->post($update)->assertOk();
    $updateId = $update['update_id'];
    $botId = (int) TelegramUpdate::query()->where('update_id', $updateId)->sole()->bot_id;
    $dir = $this->rendezvous;

    [, [$elapsed, $counter]] = concurrently([
        static function () use ($dir, $id): void {
            ActionLogTestDatabase::await($dir.'/reply');
            DB::transaction(static function () use ($dir, $id): void {
                DB::table('users')->where('id', $id)->update(['updated_at' => now()]);
                touch($dir.'/locked');
                ActionLogTestDatabase::await($dir.'/done');
            });
        },
        static function () use ($dir, $botId, $updateId): array {
            config(['telegram.metrics.driver' => 'array']);
            Http::preventStrayRequests();
            $api = FakeBotApi::install();
            $lockStart = null;
            $api->during('sendMessage', static function () use ($dir, &$lockStart): void {
                touch($dir.'/reply');
                ActionLogTestDatabase::await($dir.'/locked');
                $lockStart = microtime(true);
            });

            try {
                app()->call([new ProcessTelegramUpdateJob($botId, $updateId), 'handle']);

                return [$lockStart === null ? 99.0 : microtime(true) - $lockStart, app(BotMetrics::class)->read('bot_events_write_failed_total')];
            } finally {
                touch($dir.'/done');
            }
        },
    ]);

    expect($elapsed)->toBeLessThan(1.0)
        ->and($counter)->toBe([])
        ->and(ActionLogEntry::query()->where('user_id', $id)->pluck('name')->all())->toBe(['bot_command']);
});

it('serializes a flush and erasure around the user row in either order', function (bool $flushFirst): void {
    $id = User::factory()->telegram()->create()->id;
    ActionLogEntry::factory()->create(['user_id' => $id]);
    $dir = $this->rendezvous;

    [[$inserted, $counter], $erased] = concurrently([
        static function () use ($id, $dir, $flushFirst): array {
            config(['telegram.metrics.driver' => 'array']);
            $user = User::query()->findOrFail($id);
            $inserted = 0;
            if (! $flushFirst) {
                DB::connection()->beforeExecuting(static function (string $sql) use ($dir): void {
                    if (str_contains($sql, 'from "users"') && str_ends_with($sql, 'for key share')) {
                        ActionLogTestDatabase::await($dir.'/first-locked');
                        touch($dir.'/second-ready');
                    }
                });
            }

            DB::listen(static function (QueryExecuted $query) use ($dir, $flushFirst, &$inserted): void {
                if ($flushFirst && str_contains($query->sql, 'from "users"') && str_ends_with($query->sql, 'for key share')) {
                    touch($dir.'/first-locked');
                    ActionLogTestDatabase::await($dir.'/second-ready');
                }

                if (str_starts_with($query->sql, 'insert into "user_action_log"')) {
                    $inserted++;
                }
            });

            $events = app(BotEvents::class);
            $events->scope($user, static function () use ($user, $events, $dir): void {
                $events->add($user, 'bot_command', ['command' => 'help']);
                touch($dir.'/buffered');
            });

            return [$inserted, app(BotMetrics::class)->read('bot_events_write_failed_total')];
        },
        static function () use ($id, $dir, $flushFirst): bool {
            config(['erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger', 'telegram.metrics.driver' => 'array']);
            Queue::fake();
            Storage::set('erasure-ledger', Storage::build(['driver' => 'local', 'root' => $dir.'/ledger']));
            Storage::set('tmp', Storage::build(['driver' => 'local', 'root' => $dir.'/tmp']));
            $user = User::query()->findOrFail($id);
            ActionLogTestDatabase::await($dir.'/buffered');

            if ($flushFirst) {
                ActionLogTestDatabase::await($dir.'/first-locked');
                DB::connection()->beforeExecuting(static function (string $sql) use ($dir): void {
                    if (str_contains($sql, 'from "users"') && str_ends_with($sql, 'for update')) {
                        touch($dir.'/second-ready');
                    }
                });
            } else {
                DB::listen(static function (QueryExecuted $query) use ($dir): void {
                    if (str_contains($query->sql, 'from "users"') && str_ends_with($query->sql, 'for update')) {
                        touch($dir.'/first-locked');
                        ActionLogTestDatabase::await($dir.'/second-ready');
                    }
                });
            }

            app(ErasureService::class)->erase($user, 'bot');

            return ! User::query()->whereKey($id)->exists();
        },
    ]);

    expect($inserted)->toBe($flushFirst ? 1 : 0)
        ->and($counter)->toBe([])
        ->and($erased)->toBeTrue()
        ->and(ActionLogEntry::query()->where('user_id', $id)->exists())->toBeFalse();
})->with(['flush first' => true, 'erasure first' => false]);
