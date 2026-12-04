<?php

use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\TelegramUpdate;
use App\Telegram\Updates\LedgerResult;
use App\Telegram\Updates\UpdateLedger;
use App\Telegram\Updates\UpdateProcessor;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Tests\Support\Telegram\RecordingUpdateProcessor;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-50, "Feature — WebhookLedgerTest" (KV-TG-002, SEC-REQ-009): one row and one job per (bot_id, update_id), the type
 * filter, the 400 of a malformed body and the 5xx of a store that cannot happen. Row 3 (ten parallel deliveries) is
 * `tests/Pgsql/WebhookLedgerRaceTest.php`.
 */

const LEDGER_BOT_ID = 123456789;

beforeEach(function (): void {
    Queue::fake();
    $this->factory = new UpdateFactory;
    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $record): void {
        $this->logged[] = ['level' => $record->level, 'text' => $record->message.' '.json_encode($record->context)];
    });
});

/** Runs every job the fake queue holds, as a worker would, with the bound processor. */
function runQueuedUpdateJobs(): void
{
    foreach (Queue::pushedJobs()[ProcessTelegramUpdateJob::class] ?? [] as $pushed) {
        app()->call([$pushed['job'], 'handle']);
    }
}

it('stores a new update once, answers ok at once and queues one job on the telegram queue', function (): void {
    $update = $this->factory->command('/start');

    $this->factory->post($update)->assertOk()->assertExactJson(['ok' => true]);

    $row = TelegramUpdate::query()->sole();
    expect($row->bot_id)->toBe(LEDGER_BOT_ID)
        ->and($row->update_id)->toBe($update['update_id'])
        ->and($row->update_type)->toBe('message')
        ->and($row->chat_id)->toBe(UpdateFactory::FIRST_USER_ID)
        ->and($row->from_user_id)->toBe(UpdateFactory::FIRST_USER_ID)
        ->and($row->status)->toBe(TelegramUpdateStatus::Received)
        ->and($row->payload['message']['text'])->toBe('/start');
    Queue::assertPushedOn('telegram', ProcessTelegramUpdateJob::class, fn (ProcessTelegramUpdateJob $job): bool => $job->botId === LEDGER_BOT_ID && $job->updateId === $update['update_id']);
    Queue::assertCount(1);
});

it('answers a repeated update with duplicate, keeps one row and processes it once', function (): void {
    $processor = new RecordingUpdateProcessor;
    app()->instance(UpdateProcessor::class, $processor);
    $update = $this->factory->command('/start');

    $this->factory->post($update)->assertOk()->assertExactJson(['ok' => true]);
    $this->factory->post($update)->assertOk()->assertExactJson(['ok' => true, 'duplicate' => true]);
    $this->factory->post($update)->assertOk()->assertExactJson(['ok' => true, 'duplicate' => true]);
    runQueuedUpdateJobs();
    $this->factory->post($update)->assertOk()->assertExactJson(['ok' => true, 'duplicate' => true]);

    expect(TelegramUpdate::query()->count())->toBe(1)
        ->and(TelegramUpdate::query()->sole()->status)->toBe(TelegramUpdateStatus::Done)
        ->and($processor->updateIds())->toBe([$update['update_id']]);
    Queue::assertCount(3);
});

it('keeps the same update_id of two bots apart and processes both', function (): void {
    $processor = new RecordingUpdateProcessor;
    app()->instance(UpdateProcessor::class, $processor);
    $update = $this->factory->text();

    $this->factory->post($update)->assertExactJson(['ok' => true]);
    config(['telegram.bot.token' => '987654321:TEST-homi-second-synthetic-token']);
    $this->factory->post($update)->assertExactJson(['ok' => true]);
    runQueuedUpdateJobs();

    expect(TelegramUpdate::query()->orderBy('bot_id')->pluck('bot_id')->all())->toBe([LEDGER_BOT_ID, 987654321])
        ->and(TelegramUpdate::query()->where('status', TelegramUpdateStatus::Done->value)->count())->toBe(2)
        ->and($processor->updateIds())->toBe([$update['update_id'], $update['update_id']]);
});

it('stores the chat and the sender of a callback, a membership change, a group message and an inline callback', function (): void {
    $this->factory->post($this->factory->callback('noop:1'))->assertOk();
    $this->factory->post($this->factory->myChatMember('kicked'))->assertOk();
    $this->factory->post($this->factory->inlineCallback())->assertOk();
    $this->factory->post($this->factory->inGroup()->text())->assertOk();
    $this->factory->post($this->factory->myChatMember('member'))->assertOk();

    $user = UpdateFactory::FIRST_USER_ID;
    expect(TelegramUpdate::query()->orderBy('update_id')->get(['update_type', 'chat_id', 'from_user_id'])->toArray())->toBe([
        ['update_type' => 'callback_query', 'chat_id' => $user, 'from_user_id' => $user],
        ['update_type' => 'my_chat_member', 'chat_id' => $user, 'from_user_id' => $user],
        ['update_type' => 'callback_query', 'chat_id' => null, 'from_user_id' => $user],
        ['update_type' => 'message', 'chat_id' => UpdateFactory::GROUP_ID, 'from_user_id' => $user],
        ['update_type' => 'my_chat_member', 'chat_id' => UpdateFactory::GROUP_ID, 'from_user_id' => $user],
    ]);
});

it('queues the job again when Telegram repeats an update whose first job was never queued', function (): void {
    Queue::swap(new class(app()) extends QueueFake
    {
        public bool $failedOnce = false;

        public function push($job, $data = '', $queue = null): mixed
        {
            if (! $this->failedOnce) {
                $this->failedOnce = true;

                throw new RuntimeException('The synthetic queue is down.');
            }

            return parent::push($job, $data, $queue);
        }
    });
    $update = $this->factory->text();

    $this->factory->post($update)->assertServerError();
    expect(TelegramUpdate::query()->sole()->status)->toBe(TelegramUpdateStatus::Received);
    Queue::assertNothingPushed();

    $this->factory->post($update)->assertOk()->assertExactJson(['ok' => true, 'duplicate' => true]);

    Queue::assertPushedOn('telegram', ProcessTelegramUpdateJob::class, fn (ProcessTelegramUpdateJob $job): bool => $job->updateId === $update['update_id']);
    Queue::assertCount(1);
    expect(TelegramUpdate::query()->count())->toBe(1);
});

it('re-arms a waiting row it queues again, so the sweep counts from the new job', function (): void {
    // The repeat may come after the first job's ten minutes; the new job gets ten of its own, and the sweep, which
    // counts from created_at, must not close the row while that job can still run (re-review L3).
    $update = $this->factory->text();
    $this->factory->post($update)->assertOk();
    TelegramUpdate::query()->update(['created_at' => now()->subMinutes(14), 'updated_at' => now()->subMinutes(14)]);

    $this->factory->post($update)->assertOk()->assertExactJson(['ok' => true, 'duplicate' => true]);
    Queue::assertCount(2);
    expect(TelegramUpdate::query()->sole()->created_at->greaterThan(now()->subMinute()))->toBeTrue();

    $this->travel(14)->minutes();
    $this->artisan('telegram:close-abandoned')->assertSuccessful();
    expect(TelegramUpdate::query()->sole()->status)->toBe(TelegramUpdateStatus::Received);
});

it('queues nothing for a repeated update that is being processed, done or failed', function (TelegramUpdateStatus $status): void {
    $update = $this->factory->text();
    $this->factory->post($update)->assertOk();
    TelegramUpdate::query()->update(['status' => $status->value]);

    $this->factory->post($update)->assertOk()->assertExactJson(['ok' => true, 'duplicate' => true]);

    Queue::assertCount(1);
})->with([TelegramUpdateStatus::Processing, TelegramUpdateStatus::Done, TelegramUpdateStatus::Failed]);

it('reads the pepper only for an update it stores', function (): void {
    config(['telegram.phone_hmac_pepper' => '']);

    $this->factory->post('{"update_id": "x"}')->assertStatus(400)->assertExactJson(['ok' => false]);
    $this->factory->post($this->factory->inlineQuery())->assertOk()->assertExactJson(['ok' => true]);
    $this->factory->post($this->factory->text())->assertServerError();

    expect(TelegramUpdate::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('answers ok to a type outside allowed_updates and stores nothing', function (string $type): void {
    $update = $this->factory->{$type}();

    $this->factory->post($update)->assertOk()->assertExactJson(['ok' => true]);

    expect(TelegramUpdate::query()->count())->toBe(0);
    Queue::assertNothingPushed();
})->with(['editedMessage', 'inlineQuery', 'chatMember']);

it('ignores an update without a type and one whose type is not configured any more', function (): void {
    $this->factory->post(['update_id' => 77])->assertOk()->assertExactJson(['ok' => true]);

    config(['telegram.webhook.allowed_updates' => ['message']]);
    $this->factory->post($this->factory->callback())->assertOk()->assertExactJson(['ok' => true]);

    expect(TelegramUpdate::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('answers 400 to a body that is not an update, and logs the request id only', function (array|string $body): void {
    $this->factory->post($body)->assertStatus(400)->assertExactJson(['ok' => false]);

    expect(TelegramUpdate::query()->count())->toBe(0)
        ->and(array_column($this->logged, 'text'))->toHaveCount(1)
        ->and($this->logged[0]['text'])->toStartWith('telegram.webhook.malformed')
        ->and($this->logged[0]['text'])->not->toContain('Synthetic');
    Queue::assertNothingPushed();
})->with([
    'empty list' => [[]],
    'empty object' => ['{}'],
    'no update_id' => [['message' => ['text' => 'Synthetic']]],
    'negative update_id' => [['update_id' => -1, 'message' => ['text' => 'Synthetic']]],
    'zero update_id' => [['update_id' => 0, 'message' => []]],
    'string update_id' => [['update_id' => '5', 'message' => []]],
    'float update_id' => ['{"update_id": 5.0, "message": {}}'],
    'a list' => [[1, 2, 3]],
    'a string' => ['"Synthetic"'],
    'not JSON' => ['Synthetic {'],
]);

it('answers 5xx without a job when the update cannot be stored, and reports one error without secrets', function (string $key, ?string $value): void {
    config([$key => $value === 'app-key' ? config('app.key') : $value]);
    $update = $this->factory->contact();

    $this->factory->post($update)->assertServerError();

    $errors = array_values(array_filter($this->logged, fn (array $record): bool => $record['level'] === 'error'));
    $text = implode("\n", array_column($this->logged, 'text'));
    expect(TelegramUpdate::query()->count())->toBe(0)
        ->and($errors)->toHaveCount(1)
        ->and($text)->not->toContain('TEST-homi-synthetic-token')
        ->and($text)->not->toContain(UpdateFactory::SECRET)
        ->and($text)->not->toContain('0000000001')
        ->and($text)->not->toContain((string) UpdateFactory::FIRST_USER_ID);
    Queue::assertNothingPushed();
})->with([
    'ledger key missing' => ['telegram.updates.encryption_key', null],
    'ledger key malformed' => ['telegram.updates.encryption_key', 'base64:c2hvcnQ='],
    'ledger key equal to APP_KEY' => ['telegram.updates.encryption_key', 'app-key'],
    'pepper missing' => ['telegram.phone_hmac_pepper', ''],
    'pepper short' => ['telegram.phone_hmac_pepper', 'short-pepper'],
    'token missing' => ['telegram.bot.token', null],
]);

it('maps a failed insert to its placeholders, so the chat id never reaches the report', function (): void {
    Schema::drop('telegram_updates');

    $this->factory->post($this->factory->text())->assertServerError();

    $text = implode("\n", array_column($this->logged, 'text'));
    expect($text)->toContain('telegram_updates')
        ->and($text)->not->toContain((string) UpdateFactory::FIRST_USER_ID);
    Queue::assertNothingPushed();
});

it('answers Stored, Duplicate and Ignored from the ledger itself', function (): void {
    $update = $this->factory->text();
    $ledger = app(UpdateLedger::class);

    expect($ledger->accept($update))->toBe(LedgerResult::Stored)
        ->and($ledger->accept($update))->toBe(LedgerResult::Duplicate)
        ->and($ledger->accept($this->factory->inlineQuery()))->toBe(LedgerResult::Ignored)
        ->and(fn () => $ledger->accept(['update_id' => 0, 'message' => []]))->toThrow(InvalidArgumentException::class);
});
