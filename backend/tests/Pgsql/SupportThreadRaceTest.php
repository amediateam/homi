<?php

use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\SupportRelay;
use App\Models\SupportThread;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Delivery\SqlState;
use App\Services\Privacy\ErasureService;
use App\Telegram\Support\SupportUpdateProcessor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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

    $relayTask = static function () use ($updateId, $sending, $erasing): int {
        SupportFlow::configure([601]);
        config(['cache.default' => 'array']);
        $api = FakeBotApi::install();
        $api->during('copyMessage', static function () use ($sending, $erasing): void {
            touch($sending);
            ActionLogTestDatabase::await($erasing);
        });

        try {
            app()->call([new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, $updateId), 'handle']);
        } finally {
            touch($sending);
        }

        return count(array_filter($api->methods(), static fn (string $method): bool => $method === 'copyMessage'));
    };

    $eraseTask = static function () use ($userId, $sending, $erasing): int {
        SupportFlow::configure([601]);
        config(['cache.default' => 'array', 'erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
        Queue::fake();
        FakeBotApi::install();
        Storage::fake('erasure-ledger');
        Storage::fake('public');
        Storage::fake('tmp');
        ActionLogTestDatabase::await($sending);

        try {
            touch($erasing);

            return app(ErasureService::class)->erase(User::query()->findOrFail($userId), 'bot')->tables['support_threads'];
        } finally {
            touch($erasing);
        }
    };

    try {
        $outcomes = concurrently([$relayTask, $eraseTask]);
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

it('lets a main-bot update of the same user complete while a support relay is in flight', function (): void {
    SupportFlow::configure([601]);
    Queue::fake();
    $updates = new UpdateFactory;
    $user = $updates->known();
    $seenBefore = now()->subDay();
    $user->forceFill(['last_seen_at' => $seenBefore])->save();
    $thread = SupportThread::factory()->create(['user_id' => $user->id, 'telegram_chat_id' => $user->telegram_user_id]);
    SupportRelay::factory()->create(['thread_id' => $thread->id, 'operator_chat_id' => 601, 'created_at' => now()]);

    $supportUpdate = $updates->text();
    $updates->postSupport($supportUpdate)->assertOk();
    $mainUpdate = $updates->command('/help');
    $updates->post($mainUpdate)->assertOk();

    $supportUpdateId = $supportUpdate['update_id'];
    $mainUpdateId = $mainUpdate['update_id'];
    $mainBotId = (int) TelegramUpdate::query()->where('update_id', $mainUpdateId)->sole()->bot_id;
    $prefix = sys_get_temp_dir().'/homi-support-main-'.bin2hex(random_bytes(12));
    $inFlight = $prefix.'-in-flight';
    $mainDone = $prefix.'-main-done';

    $supportTask = static function () use ($supportUpdateId, $inFlight, $mainDone): array {
        SupportFlow::configure([601]);
        config(['cache.default' => 'array', 'telegram.metrics.driver' => 'array']);
        $api = FakeBotApi::install();
        $txLevel = -1;
        $api->during('copyMessage', static function () use ($inFlight, $mainDone, &$txLevel): void {
            $txLevel = DB::transactionLevel();
            touch($inFlight);
            ActionLogTestDatabase::await($mainDone);
        });

        try {
            app()->call([new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, $supportUpdateId), 'handle']);
        } finally {
            touch($inFlight);
        }

        return [$txLevel, count(array_filter($api->methods(), static fn (string $method): bool => $method === 'copyMessage'))];
    };

    $mainTask = static function () use ($mainBotId, $mainUpdateId, $inFlight, $mainDone): string {
        config(['cache.default' => 'array', 'telegram.metrics.driver' => 'array']);
        Queue::fake();
        FakeBotApi::install();
        ActionLogTestDatabase::await($inFlight);

        try {
            app()->call([new ProcessTelegramUpdateJob($mainBotId, $mainUpdateId), 'handle']);

            return TelegramUpdate::query()->where('bot_id', $mainBotId)->where('update_id', $mainUpdateId)->sole()->status->value;
        } finally {
            touch($mainDone);
        }
    };

    try {
        [$supportOutcome, $mainStatus] = concurrently([$supportTask, $mainTask]);
    } finally {
        foreach ([$inFlight, $mainDone] as $flag) {
            if (is_file($flag)) {
                unlink($flag);
            }
        }
    }

    expect($supportOutcome)->toBe([0, 1])
        ->and($mainStatus)->toBe(TelegramUpdateStatus::Done->value)
        ->and($user->refresh()->last_seen_at->isAfter($seenBefore))->toBeTrue()
        ->and(TelegramUpdate::query()->where('bot_id', UpdateFactory::SUPPORT_BOT_ID)->where('update_id', $supportUpdateId)->sole()->status)->toBe(TelegramUpdateStatus::Done)
        ->and(SupportRelay::query()->count())->toBe(2);
});

it('recreates no thread when erasure commits before the support job takes its first lock', function (): void {
    SupportFlow::configure([601]);
    Queue::fake();
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    $thread = SupportThread::factory()->create(['user_id' => $user->id, 'telegram_chat_id' => $user->telegram_user_id]);
    $updates = new UpdateFactory;
    $update = $updates->text();
    $updates->postSupport($update)->assertOk();

    $rowId = TelegramUpdate::query()->where('bot_id', UpdateFactory::SUPPORT_BOT_ID)->where('update_id', $update['update_id'])->sole()->id;
    $userId = $user->id;
    $prefix = sys_get_temp_dir().'/homi-support-erased-first-'.bin2hex(random_bytes(12));
    $loaded = $prefix.'-loaded';
    $erased = $prefix.'-erased';

    $supportTask = static function () use ($rowId, $loaded, $erased): int {
        SupportFlow::configure([601]);
        config(['cache.default' => 'array']);
        $api = FakeBotApi::install();
        $row = TelegramUpdate::query()->findOrFail($rowId);
        touch($loaded);
        ActionLogTestDatabase::await($erased);

        app(SupportUpdateProcessor::class)->process($row->payload, $row);

        return count($api->calls());
    };

    $eraseTask = static function () use ($userId, $loaded, $erased): int {
        SupportFlow::configure([601]);
        config(['cache.default' => 'array', 'erasure.subject_key' => ErasureFixtures::KEY, 'erasure.ledger_disk' => 'erasure-ledger']);
        Queue::fake();
        FakeBotApi::install();
        Storage::fake('erasure-ledger');
        Storage::fake('public');
        Storage::fake('tmp');
        ActionLogTestDatabase::await($loaded);

        try {
            return app(ErasureService::class)->erase(User::query()->findOrFail($userId), 'bot')->tables['support_threads'];
        } finally {
            touch($erased);
        }
    };

    try {
        $outcomes = concurrently([$supportTask, $eraseTask]);
    } finally {
        foreach ([$loaded, $erased] as $flag) {
            if (is_file($flag)) {
                unlink($flag);
            }
        }
    }

    expect($outcomes)->toBe([0, 1])
        ->and($thread->fresh())->toBeNull()
        ->and(SupportThread::query()->count())->toBe(0)
        ->and(SupportRelay::query()->count())->toBe(0)
        ->and(TelegramUpdate::query()->count())->toBe(0);
});

it('delivers both answers and echoes when two operators answer the same thread at once', function (): void {
    SupportFlow::configure([601, 602]);
    Queue::fake();
    $thread = SupportThread::factory()->create(['telegram_chat_id' => UpdateFactory::FIRST_USER_ID]);
    SupportRelay::factory()->create(['thread_id' => $thread->id, 'operator_chat_id' => 601, 'operator_message_id' => 101, 'purpose' => 'message']);
    SupportRelay::factory()->create(['thread_id' => $thread->id, 'operator_chat_id' => 602, 'operator_message_id' => 102, 'purpose' => 'message']);

    $updates = new UpdateFactory;
    $replyOne = $updates->fromUser(601)->text();
    $replyOne['message']['reply_to_message']['message_id'] = 101;
    $updates->postSupport($replyOne)->assertOk();

    $replyTwo = $updates->fromUser(602)->text();
    $replyTwo['message']['reply_to_message']['message_id'] = 102;
    $updates->postSupport($replyTwo)->assertOk();

    $updateOneId = $replyOne['update_id'];
    $updateTwoId = $replyTwo['update_id'];
    $prefix = sys_get_temp_dir().'/homi-support-answers-'.bin2hex(random_bytes(12));
    $oneSending = $prefix.'-one';
    $twoSending = $prefix.'-two';

    $operatorOneTask = static function () use ($updateOneId, $oneSending, $twoSending): array {
        SupportFlow::configure([601, 602]);
        config(['cache.default' => 'array', 'telegram.metrics.driver' => 'array']);
        Queue::fake();
        $api = FakeBotApi::install();
        $api->during('copyMessage', static function (array $params) use ($oneSending, $twoSending): void {
            if ($params['chat_id'] === UpdateFactory::FIRST_USER_ID) {
                touch($oneSending);
                ActionLogTestDatabase::await($twoSending);
            }
        });

        $job = new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, $updateOneId);

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $job->withFakeQueueInteractions();
            app()->call([$job, 'handle']);

            if (! $job->job->isReleased()) {
                break;
            }

            Carbon::setTestNow(now()->addSeconds(2));
        }

        return [
            count(array_filter($api->calls(), static fn (array $call): bool => $call[0] === 'copyMessage' && $call[1]['chat_id'] === UpdateFactory::FIRST_USER_ID)),
            count(array_filter($api->calls(), static fn (array $call): bool => $call[0] === 'copyMessage' && $call[1]['chat_id'] === 602)),
        ];
    };

    $operatorTwoTask = static function () use ($updateTwoId, $oneSending, $twoSending): array {
        SupportFlow::configure([601, 602]);
        config(['cache.default' => 'array', 'telegram.metrics.driver' => 'array']);
        Queue::fake();
        $api = FakeBotApi::install();
        $api->during('copyMessage', static function (array $params) use ($oneSending, $twoSending): void {
            if ($params['chat_id'] === UpdateFactory::FIRST_USER_ID) {
                touch($twoSending);
                ActionLogTestDatabase::await($oneSending);
            }
        });

        $job = new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, $updateTwoId);

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $job->withFakeQueueInteractions();
            app()->call([$job, 'handle']);

            if (! $job->job->isReleased()) {
                break;
            }

            Carbon::setTestNow(now()->addSeconds(2));
        }

        return [
            count(array_filter($api->calls(), static fn (array $call): bool => $call[0] === 'copyMessage' && $call[1]['chat_id'] === UpdateFactory::FIRST_USER_ID)),
            count(array_filter($api->calls(), static fn (array $call): bool => $call[0] === 'copyMessage' && $call[1]['chat_id'] === 601)),
        ];
    };

    try {
        [$one, $two] = concurrently([$operatorOneTask, $operatorTwoTask]);
    } finally {
        foreach ([$oneSending, $twoSending] as $flag) {
            if (is_file($flag)) {
                unlink($flag);
            }
        }
    }

    expect($one)->toBe([1, 1])
        ->and($two)->toBe([1, 1])
        ->and(TelegramUpdate::query()->where('update_id', $updateOneId)->sole()->status)->toBe(TelegramUpdateStatus::Done)
        ->and(TelegramUpdate::query()->where('update_id', $updateTwoId)->sole()->status)->toBe(TelegramUpdateStatus::Done)
        ->and($thread->fresh()?->last_operator_message_at)->not->toBeNull()
        ->and(SupportRelay::query()->count())->toBe(6);
});

it('enforces PostgreSQL CHECK constraints on support_threads and support_operators', function (): void {
    $badRows = [
        'invalid thread status' => fn () => DB::table('support_threads')->insert([
            'telegram_chat_id' => 910_001, 'status' => 'archived', 'chat_state' => 'active',
        ]),
        'invalid thread chat_state' => fn () => DB::table('support_threads')->insert([
            'telegram_chat_id' => 910_002, 'status' => 'open', 'chat_state' => 'muted',
        ]),
        'blocked thread without blocked_at' => fn () => DB::table('support_threads')->insert([
            'telegram_chat_id' => 910_003, 'status' => 'blocked', 'chat_state' => 'active', 'blocked_at' => null,
        ]),
        'invalid operator chat_state' => fn () => DB::table('support_operators')->insert([
            'telegram_user_id' => 920_001, 'chat_state' => 'muted',
        ]),
    ];

    foreach ($badRows as $label => $insert) {
        try {
            $insert();
            test()->fail("Expected CHECK constraint to refuse {$label}.");
        } catch (QueryException $e) {
            expect(SqlState::of($e))->toBe('23514');
        }
    }

    DB::table('support_threads')->insert([
        'telegram_chat_id' => 910_004,
        'status' => 'blocked',
        'chat_state' => null,
        'locale' => null,
        'blocked_at' => now(),
    ]);

    expect(SupportThread::query()->where('telegram_chat_id', 910_004)->exists())->toBeTrue();
});
