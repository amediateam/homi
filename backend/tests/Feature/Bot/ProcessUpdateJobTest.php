<?php

use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\TelegramUpdate;
use App\Telegram\Updates\UpdateProcessingFailed;
use App\Telegram\Updates\UpdateProcessor;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Telegram\RecordingUpdateProcessor;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-50, "Feature — ProcessUpdateJobTest" (KV-TG-002, SEC-REQ-010): the atomic claim, the order per chat, the
 * re-claim of an orphan and the failure path. Jobs are run as a worker runs them (`handle()` through the container),
 * with a recording processor bound in place of the null one.
 */

const JOB_BOT_ID = 123456789;

beforeEach(function (): void {
    Queue::fake();
    $this->factory = new UpdateFactory;
    $this->processor = new RecordingUpdateProcessor;
    app()->instance(UpdateProcessor::class, $this->processor);
});

function updateJob(int $updateId, int $botId = JOB_BOT_ID): ProcessTelegramUpdateJob
{
    return new ProcessTelegramUpdateJob($botId, $updateId);
}

function runUpdateJob(ProcessTelegramUpdateJob $job): void
{
    app()->call([$job, 'handle']);
}

function ledgerRow(int $updateId): TelegramUpdate
{
    return TelegramUpdate::query()->where('update_id', $updateId)->sole();
}

it('is queued on telegram with the two ids only, and its budget is the one of the spec', function (): void {
    $job = updateJob(42);
    $serialized = serialize($job);

    expect($job->queue)->toBe('telegram')
        ->and($job->tries)->toBe(0)
        ->and($job->maxExceptions)->toBe(3)
        ->and($job->timeout)->toBe(25)
        ->and($job->backoff)->toBe([2, 10])
        ->and($job->retryUntil()->getTimestamp())->toBe(now()->addMinutes(10)->getTimestamp())
        ->and($serialized)->not->toContain('TEST-homi-synthetic-token')
        ->and($serialized)->not->toContain('payload');
});

it('processes a stored update and marks it done', function (): void {
    $update = $this->factory->text();
    $this->factory->post($update)->assertOk();

    runUpdateJob(updateJob($update['update_id']));

    $row = ledgerRow($update['update_id']);
    expect($row->status)->toBe(TelegramUpdateStatus::Done)
        ->and($row->processed_at)->not->toBeNull()
        ->and($this->processor->updateIds())->toBe([$update['update_id']]);
});

it('claims nothing when the job runs a second time for one row', function (): void {
    $update = $this->factory->text();
    $this->factory->post($update)->assertOk();

    runUpdateJob(updateJob($update['update_id']));
    runUpdateJob(updateJob($update['update_id']));

    expect($this->processor->processed)->toHaveCount(1)
        ->and(ledgerRow($update['update_id'])->status)->toBe(TelegramUpdateStatus::Done);
});

it('ends quietly when the row is gone', function (): void {
    runUpdateJob(updateJob(999));

    expect($this->processor->processed)->toBe([]);
});

it('releases a later update of a chat for a second until the earlier one is done', function (): void {
    $first = $this->factory->text('first');
    $second = $this->factory->text('second');
    $this->factory->post($first)->assertOk();
    $this->factory->post($second)->assertOk();

    $later = updateJob($second['update_id'])->withFakeQueueInteractions();
    runUpdateJob($later);
    $later->assertReleased(delay: 1);
    expect($this->processor->processed)->toBe([])
        ->and(ledgerRow($second['update_id'])->status)->toBe(TelegramUpdateStatus::Received);

    runUpdateJob(updateJob($first['update_id']));
    $retry = updateJob($second['update_id'])->withFakeQueueInteractions();
    runUpdateJob($retry);

    $retry->assertNotReleased();
    expect($this->processor->updateIds())->toBe([$first['update_id'], $second['update_id']])
        ->and(ledgerRow($second['update_id'])->status)->toBe(TelegramUpdateStatus::Done);
});

it('waits for an earlier update that is being processed as well', function (): void {
    TelegramUpdate::factory()->processing()->create(['update_id' => 10]);
    TelegramUpdate::factory()->create(['update_id' => 11]);

    $job = updateJob(11)->withFakeQueueInteractions();
    runUpdateJob($job);

    $job->assertReleased(delay: 1);
});

it('is not held up for good by an earlier update whose own job can no longer run', function (string $status): void {
    // The earlier row's job had ten minutes (retryUntil) from the insert: a row still waiting after them was lost
    // (a dispatch that never reached the queue, a done write that failed) and would block the chat until the prune.
    TelegramUpdate::factory()->create(['update_id' => 9, 'status' => $status, 'created_at' => now()->subMinutes(11), 'updated_at' => now()->subMinutes(11)]);
    TelegramUpdate::factory()->create(['update_id' => 10, 'status' => $status, 'created_at' => now()->subMinutes(9), 'updated_at' => now()->subMinutes(9)]);
    TelegramUpdate::factory()->create(['update_id' => 11]);

    $waiting = updateJob(11)->withFakeQueueInteractions();
    runUpdateJob($waiting);
    $waiting->assertReleased(delay: 1);

    TelegramUpdate::query()->where('update_id', 10)->update(['created_at' => now()->subMinutes(11)]);
    $free = updateJob(11)->withFakeQueueInteractions();
    runUpdateJob($free);

    $free->assertNotReleased();
    expect(ledgerRow(11)->status)->toBe(TelegramUpdateStatus::Done);
})->with([
    'received' => TelegramUpdateStatus::Received->value,
    'processing' => TelegramUpdateStatus::Processing->value,
]);

it('is not held up by another chat, a failed earlier update or another bot', function (): void {
    TelegramUpdate::factory()->forChat(20_000_002)->create(['update_id' => 10]);
    TelegramUpdate::factory()->create(['update_id' => 9, 'status' => TelegramUpdateStatus::Failed]);
    TelegramUpdate::factory()->create(['update_id' => 8, 'bot_id' => 987654321]);
    TelegramUpdate::factory()->create(['update_id' => 11]);

    $job = updateJob(11)->withFakeQueueInteractions();
    runUpdateJob($job);

    $job->assertNotReleased();
    expect(ledgerRow(11)->status)->toBe(TelegramUpdateStatus::Done)
        ->and(ledgerRow(10)->status)->toBe(TelegramUpdateStatus::Received);
});

it('puts the row back after each exception and marks it failed after the third, with no payload text', function (): void {
    $this->processor->failures = 3;
    $update = $this->factory->text('Synthetic private words');
    $this->factory->post($update)->assertOk()->assertExactJson(['ok' => true]);
    $last = null;

    foreach (range(1, 3) as $attempt) {
        try {
            runUpdateJob(updateJob($update['update_id']));
        } catch (RuntimeException $e) {
            $last = $e;
        }

        expect(ledgerRow($update['update_id'])->status)->toBe(TelegramUpdateStatus::Received);
    }

    updateJob($update['update_id'])->failed($last);

    $row = ledgerRow($update['update_id']);
    expect($last)->toBeInstanceOf(UpdateProcessingFailed::class)
        ->and($last?->getPrevious())->toBeNull()
        ->and($this->processor->processed)->toHaveCount(3)
        ->and($row->status)->toBe(TelegramUpdateStatus::Failed)
        ->and($row->error)->toMatch('/^RuntimeException at RecordingUpdateProcessor\.php:\d+$/')
        ->and($row->error)->not->toContain('Synthetic private words')
        ->and($this->processor->failedCalls)->toHaveCount(1);
});

it('scrubs tokens, secrets, Bot API paths and long digit runs from the error', function (): void {
    $e = new RuntimeException('Call to https://api.telegram.org/bot123456789:TEST-homi-synthetic-token/sendMessage for chat 10000001 phone +998000000001 with '.UpdateFactory::SECRET.' and 55555:abcdefghijklmnopqrstuvwxyz');

    $error = ProcessTelegramUpdateJob::describe($e);

    expect($error)->toStartWith('RuntimeException: ')
        ->and($error)->not->toContain('TEST-homi-synthetic-token')
        ->and($error)->not->toContain(UpdateFactory::SECRET)
        ->and($error)->not->toContain('10000001')
        ->and($error)->not->toContain('998000000001')
        ->and($error)->not->toContain('abcdefghijklmnopqrstuvwxyz')
        ->and(mb_strlen(ProcessTelegramUpdateJob::describe(new RuntimeException(str_repeat('x', 500)))))->toBe(strlen('RuntimeException: ') + 200);
});

it('swallows and logs by class what the processor\'s failure notice throws', function (): void {
    $this->processor->failedThrows = true;
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $record) use (&$logged): void {
        $logged[] = $record->message.' '.json_encode($record->context);
    });
    TelegramUpdate::factory()->create(['update_id' => 12]);

    updateJob(12)->failed(new RuntimeException('boom'));

    expect(ledgerRow(12)->status)->toBe(TelegramUpdateStatus::Failed)
        ->and($logged)->toBe(['telegram.update.failed_handler_threw {"exception_class":"RuntimeException"}']);
});

it('re-claims a row left processing longer than the timeout and finishes it', function (): void {
    TelegramUpdate::factory()->processing()->create(['update_id' => 13]);
    DB::table('telegram_updates')->where('update_id', 13)->update(['updated_at' => now()->subSeconds(61)]);

    runUpdateJob(updateJob(13));

    expect(ledgerRow(13)->status)->toBe(TelegramUpdateStatus::Done)
        ->and($this->processor->updateIds())->toBe([13]);
});

it('leaves a row that another worker is processing right now', function (): void {
    TelegramUpdate::factory()->processing()->create(['update_id' => 14]);
    DB::table('telegram_updates')->where('update_id', 14)->update(['updated_at' => now()->subSeconds(5)]);

    runUpdateJob(updateJob(14));

    expect(ledgerRow(14)->status)->toBe(TelegramUpdateStatus::Processing)
        ->and($this->processor->processed)->toBe([]);
});

it('leaves a row another job has just claimed when its own job fails', function (): void {
    // Two jobs of one row exist after a repeat was queued again (re-review L2): the failure of the first must not mark
    // failed, nor announce as failed, the row the second is processing.
    TelegramUpdate::factory()->processing()->create(['update_id' => 17, 'updated_at' => now()->subSeconds(5)]);

    updateJob(17)->failed(new RuntimeException('The first job ran out of time.'));

    expect(ledgerRow(17)->status)->toBe(TelegramUpdateStatus::Processing)
        ->and($this->processor->failedCalls)->toBe([]);

    TelegramUpdate::query()->where('update_id', 17)->update(['updated_at' => now()->subSeconds(61)]);
    updateJob(17)->failed(new RuntimeException('The first job ran out of time.'));

    expect(ledgerRow(17)->status)->toBe(TelegramUpdateStatus::Failed)
        ->and($this->processor->failedCalls)->toHaveCount(1);
});

it('does not touch a row that is done or failed already', function (TelegramUpdateStatus $status): void {
    TelegramUpdate::factory()->create(['update_id' => 15, 'status' => $status]);

    runUpdateJob(updateJob(15));

    expect(ledgerRow(15)->status)->toBe($status)
        ->and($this->processor->processed)->toBe([]);
})->with([TelegramUpdateStatus::Done, TelegramUpdateStatus::Failed]);

it('is not an error when the processor erased the row of its own update', function (): void {
    app()->instance(UpdateProcessor::class, new class implements UpdateProcessor
    {
        public function process(array $update, TelegramUpdate $row): void
        {
            TelegramUpdate::query()->forChat((int) $row->chat_id)->delete();
        }

        public function failed(array $update, TelegramUpdate $row, Throwable $e): void {}
    });
    TelegramUpdate::factory()->create(['update_id' => 16]);

    runUpdateJob(updateJob(16));

    expect(TelegramUpdate::query()->count())->toBe(0);
});
