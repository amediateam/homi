<?php

use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\SupportRelay;
use App\Models\SupportThread;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Privacy\ErasureService;
use App\Telegram\Support\SupportUpdateProcessor;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Bot\ActionLogTestDatabase;
use Tests\Support\ErasureFixtures;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\SupportFlow;
use Tests\Support\Telegram\UpdateFactory;

it('opens one thread when ten first support messages race', function (): void {
    SupportFlow::configure([]);
    Queue::fake();
    $updates = new UpdateFactory;
    $ids = [];

    for ($count = 0; $count < 10; $count++) {
        $update = $updates->text();
        $updates->postSupport($update)->assertOk();
        $ids[] = TelegramUpdate::query()->where('update_id', $update['update_id'])->sole()->id;
    }

    $start = microtime(true) + 2.0;
    $tasks = [];

    /** Each task is its own statement: a serialized closure is read back from its source line, so a task built inside an arrow function on the same line would carry that arrow function instead. */
    foreach ($ids as $id) {
        $tasks[] = static function () use ($id, $start): int {
            SupportFlow::configure([]);
            config(['cache.default' => 'array']);
            FakeBotApi::install();
            $row = TelegramUpdate::query()->findOrFail($id);
            if (microtime(true) < $start) {
                time_sleep_until($start);
            }

            app(SupportUpdateProcessor::class)->process($row->payload, $row);

            return SupportThread::query()->sole()->id;
        };
    }

    concurrently($tasks);

    expect(SupportThread::query()->count())->toBe(1);
});

it('erases the thread and a relay that was in flight when erasure started', function (): void {
    SupportFlow::configure([601]);
    Queue::fake();
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    $thread = SupportThread::factory()->create(['user_id' => $user->id, 'telegram_chat_id' => $user->telegram_user_id]);
    SupportRelay::factory()->create(['thread_id' => $thread->id, 'operator_chat_id' => 601]);
    $updates = new UpdateFactory;
    $update = $updates->text();
    $updates->postSupport($update)->assertOk();

    $userId = $user->id;
    $updateId = $update['update_id'];
    $prefix = sys_get_temp_dir().'/homi-support-race-'.bin2hex(random_bytes(12));
    $sending = $prefix.'-sending';
    $erasing = $prefix.'-erasing';

    try {
        $outcomes = concurrently([
            static function () use ($updateId, $sending, $erasing): int {
                SupportFlow::configure([601]);
                config(['cache.default' => 'array']);
                $api = FakeBotApi::install();
                $api->during('copyMessage', static function () use ($sending, $erasing): void {
                    touch($sending);
                    ActionLogTestDatabase::await($erasing);
                });

                app()->call([new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, $updateId), 'handle']);

                return count(array_filter($api->methods(), static fn (string $method): bool => $method === 'copyMessage'));
            },
            static function () use ($userId, $sending, $erasing): int {
                SupportFlow::configure([601]);
                config(['cache.default' => 'array', 'erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
                Queue::fake();
                FakeBotApi::install();
                Storage::fake('erasure-ledger');
                Storage::fake('public');
                Storage::fake('tmp');
                ActionLogTestDatabase::await($sending);
                touch($erasing);

                return app(ErasureService::class)->erase(User::query()->findOrFail($userId), 'bot')->tables['support_threads'];
            },
        ]);
    } finally {
        foreach ([$sending, $erasing] as $flag) {
            if (is_file($flag)) {
                unlink($flag);
            }
        }
    }

    expect($outcomes)->toBe([1, 1])
        ->and($thread->fresh())->toBeNull()
        ->and(SupportRelay::query()->count())->toBe(0)
        ->and(TelegramUpdate::query()->count())->toBe(0);
});
