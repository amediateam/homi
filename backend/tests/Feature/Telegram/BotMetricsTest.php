<?php

use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\TelegramUpdate;
use App\Services\Telegram\Metrics\ArrayBotMetrics;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Services\Telegram\Metrics\MetricLabels;
use App\Services\Telegram\Metrics\RedisBotMetrics;
use App\Telegram\Updates\NullUpdateProcessor;
use App\Telegram\Updates\UpdateProcessor;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\Support\Telegram\RecordingUpdateProcessor;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-50, "Unit — client and kit" row 14 (created under Feature: it needs the container and the Redis facade) and the
 * counters of step 10: both drivers store the same values under the documented hash key and sorted label field; the
 * Redis driver runs against a fake connection, because CI starts no Redis service; `webhook_requests_total` is counted
 * by the outermost middleware of the `hooks` group, and the ledger and the job count
 * `telegram_updates_processed_total`. No field of any metric ever holds a chat id or a user id.
 */

/** A Redis connection that keeps hashes in memory, for the Redis driver without a Redis server. */
function fakeRedisConnection(): object
{
    return new class
    {
        /** @var array<string, array<string, string>> */
        public array $hashes = [];

        public function hincrby(string $key, string $field, int $by): int
        {
            $this->hashes[$key][$field] = (string) ((int) ($this->hashes[$key][$field] ?? 0) + $by);

            return (int) $this->hashes[$key][$field];
        }

        public function hset(string $key, string $field, string $value): int
        {
            $this->hashes[$key][$field] = $value;

            return 1;
        }

        /** @return array<string, string> */
        public function hgetall(string $key): array
        {
            return $this->hashes[$key] ?? [];
        }
    };
}

/** Records the same calls on a driver. */
function recordSampleMetrics(BotMetrics $metrics): void
{
    $metrics->increment('webhook_requests_total', ['status' => '200']);
    $metrics->increment('webhook_requests_total', ['status' => '200']);
    $metrics->increment('webhook_requests_total', ['status' => '403'], 3);
    $metrics->increment('telegram_updates_processed_total', ['type' => 'message', 'result' => 'done']);
    $metrics->gauge('telegram_webhook_pending_updates', 7);
    $metrics->gauge('telegram_health_last_run_timestamp', 1_790_000_000);
}

it('stores the same values in both drivers, under ops:metrics:<metric> with the sorted label field', function (): void {
    $connection = fakeRedisConnection();
    Redis::shouldReceive('connection')->andReturn($connection);
    $array = new ArrayBotMetrics;
    $redis = new RedisBotMetrics;

    recordSampleMetrics($array);
    recordSampleMetrics($redis);

    foreach (['webhook_requests_total', 'telegram_updates_processed_total', 'telegram_webhook_pending_updates', 'telegram_health_last_run_timestamp'] as $metric) {
        expect($redis->read($metric))->toBe($array->read($metric));
    }

    expect(array_keys($connection->hashes))->toBe([
        'ops:metrics:webhook_requests_total',
        'ops:metrics:telegram_updates_processed_total',
        'ops:metrics:telegram_webhook_pending_updates',
        'ops:metrics:telegram_health_last_run_timestamp',
    ])
        ->and($connection->hashes['ops:metrics:webhook_requests_total'])->toBe(['status=200' => '2', 'status=403' => '3'])
        ->and($connection->hashes['ops:metrics:telegram_updates_processed_total'])->toBe(['result=done,type=message' => '1'])
        ->and($connection->hashes['ops:metrics:telegram_webhook_pending_updates'])->toBe(['_' => '7'])
        ->and($array->read('telegram_webhook_pending_updates'))->toBe(['_' => 7]);
});

it('sorts the labels whatever order they are given in', function (): void {
    expect(MetricLabels::field(['type' => 'message', 'result' => 'done']))->toBe('result=done,type=message')
        ->and(MetricLabels::field(['result' => 'done', 'type' => 'message']))->toBe('result=done,type=message')
        ->and(MetricLabels::field([]))->toBe('_')
        ->and(MetricLabels::field(['method' => 'sendMessage', 'result' => '5xx']))->toBe('method=sendMessage,result=5xx')
        ->and(MetricLabels::field(['cause' => 'source_busy']))->toBe('cause=source_busy')
        ->and(MetricLabels::field(['reason' => 'listing_gone']))->toBe('reason=listing_gone');
});

it('refuses an id, a phone, a free text or an unknown label name as a label, in both drivers', function (array $labels): void {
    Redis::shouldReceive('connection')->never();

    expect(fn () => (new ArrayBotMetrics)->increment('webhook_requests_total', $labels))->toThrow(InvalidArgumentException::class)
        ->and(fn () => (new RedisBotMetrics)->increment('webhook_requests_total', $labels))->toThrow(InvalidArgumentException::class)
        ->and(fn () => (new RedisBotMetrics)->gauge('telegram_webhook_pending_updates', 1, $labels))->toThrow(InvalidArgumentException::class);
})->with([
    'a chat id label' => [['chat_id' => 'x']],
    'a user label' => [['user' => 'x']],
    'a chat id as a value' => [['status' => (string) UpdateFactory::FIRST_USER_ID]],
    'a negative group id as a value' => [['type' => (string) UpdateFactory::GROUP_ID]],
    'a phone as a value' => [['result' => '+998000000001']],
    'free text' => [['result' => 'bot was blocked']],
    'a separator' => [['type' => 'a,b=c']],
    'a cause outside the allow-list' => [['cause' => 'unexpected-cause']],
    'a reason outside the allow-list' => [['reason' => 'unexpected-reason']],
]);

it('loses a metric, and logs its class only, when Redis does not answer', function (): void {
    Redis::shouldReceive('connection')->andThrow(new RuntimeException('Connection refused to 10.0.0.1:6379'));
    $logged = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $record) use ($logged): void {
        $logged[] = [$record->level, $record->message, $record->context];
    });
    $metrics = new RedisBotMetrics;

    $metrics->increment('webhook_requests_total', ['status' => '200']);
    $metrics->gauge('telegram_webhook_pending_updates', 1);

    expect($metrics->read('webhook_requests_total'))->toBe([])
        ->and($logged->getArrayCopy())->toBe(array_fill(0, 3, ['warning', 'telegram.metrics.unavailable', ['exception_class' => RuntimeException::class]]));
});

it('uses the array driver under testing and the Redis driver elsewhere', function (): void {
    expect(config('telegram.metrics.driver'))->toBe('array')
        ->and(app(BotMetrics::class))->toBeInstanceOf(ArrayBotMetrics::class)
        ->and(app(BotMetrics::class))->toBe(app(BotMetrics::class));

    config(['telegram.metrics.driver' => 'redis']);
    app()->forgetInstance(BotMetrics::class);

    expect(app(BotMetrics::class))->toBeInstanceOf(RedisBotMetrics::class);
});

it('counts every webhook answer by status in the outermost middleware: 200, duplicate, 400, 403, 413, 415, 429 and a 5xx', function (): void {
    Queue::fake();
    config(['telegram.webhook.rate_limit' => 7]);
    $factory = new UpdateFactory;
    $update = $factory->text();

    $factory->post($update)->assertOk();
    $factory->post($update)->assertOk();
    $factory->post(['update_id' => -1])->assertStatus(400);
    $factory->post($factory->text(), 'wrong-secret-wrong-secret-wrong-secret')->assertForbidden();
    $factory->post($factory->text(), headers: ['Content-Type' => 'text/plain'])->assertStatus(415);
    config(['telegram.updates.encryption_key' => '']);
    $factory->post($factory->text())->assertStatus(500);
    config(['telegram.webhook.max_body_bytes' => 16]);
    $factory->post($factory->text())->assertStatus(413);
    $factory->post($factory->text())->assertTooManyRequests();

    expect(app(BotMetrics::class)->read('webhook_requests_total'))->toBe([
        'status=200' => 2,
        'status=400' => 1,
        'status=403' => 1,
        'status=413' => 1,
        'status=415' => 1,
        'status=429' => 1,
        'status=500' => 1,
    ]);
});

it('counts a duplicate and an ignored type in the ledger, with an unknown type as other', function (): void {
    Queue::fake();
    $factory = new UpdateFactory;
    $update = $factory->text();

    $factory->post($update)->assertOk();
    $factory->post($update)->assertOk();
    $factory->post($factory->editedMessage())->assertOk();
    $factory->post(['update_id' => 900_000_001, 'x,y=z' => ['chat' => ['id' => UpdateFactory::FIRST_USER_ID]]])->assertOk();

    expect(app(BotMetrics::class)->read('telegram_updates_processed_total'))->toBe([
        'result=duplicate,type=message' => 1,
        'result=ignored,type=edited_message' => 1,
        'result=ignored,type=other' => 1,
    ]);
});

it('counts done, ignored and failed in the job, once per update', function (): void {
    Queue::fake();
    app()->instance(UpdateProcessor::class, new NullUpdateProcessor);
    $factory = new UpdateFactory;
    $first = $factory->text();
    $second = $factory->callback();
    $factory->post($first)->assertOk();
    $factory->post($second)->assertOk();

    app()->call([new ProcessTelegramUpdateJob(123456789, $first['update_id']), 'handle']);
    app()->call([new ProcessTelegramUpdateJob(123456789, $first['update_id']), 'handle']);

    $processor = new RecordingUpdateProcessor(failures: 1);
    app()->instance(UpdateProcessor::class, $processor);
    $job = new ProcessTelegramUpdateJob(123456789, $second['update_id']);

    try {
        app()->call([$job, 'handle']);
    } catch (Throwable $e) {
        $job->failed($e);
        $job->failed($e);
    }

    expect(TelegramUpdate::query()->where('update_id', $second['update_id'])->sole()->status)->toBe(TelegramUpdateStatus::Failed)
        ->and(app(BotMetrics::class)->read('telegram_updates_processed_total'))->toBe([
            'result=failed,type=callback_query' => 1,
            'result=ignored,type=message' => 1,
        ]);
});

it('never puts a chat id, a user id or the token into any field of any metric of a whole flow', function (): void {
    Queue::fake();
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID + 7);
    app()->instance(UpdateProcessor::class, new RecordingUpdateProcessor);
    $updates = [$factory->text(), $factory->callback(), $factory->contact(), $factory->myChatMember(), $factory->inGroup()->text()];

    foreach ($updates as $update) {
        $factory->post($update)->assertOk();
        $factory->post($update)->assertOk();
    }

    foreach (Queue::pushedJobs()[ProcessTelegramUpdateJob::class] ?? [] as $pushed) {
        app()->call([$pushed['job'], 'handle']);
    }

    $metrics = app(BotMetrics::class);
    assert($metrics instanceof ArrayBotMetrics);
    $stored = json_encode($metrics->all(), JSON_THROW_ON_ERROR);

    expect($metrics->read('telegram_updates_processed_total'))->toBe([
        'result=done,type=callback_query' => 1,
        'result=done,type=message' => 3,
        'result=done,type=my_chat_member' => 1,
        'result=duplicate,type=callback_query' => 1,
        'result=duplicate,type=message' => 3,
        'result=duplicate,type=my_chat_member' => 1,
    ])
        ->and($stored)->not->toContain((string) (UpdateFactory::FIRST_USER_ID + 7))
        ->and($stored)->not->toContain(ltrim((string) UpdateFactory::GROUP_ID, '-'))
        ->and($stored)->not->toContain('TEST-homi-synthetic-token')
        ->and(preg_match('/\d{4,}/', implode(',', array_merge(...array_values(array_map(array_keys(...), $metrics->all()))))))->toBe(0);
});

it('counts each row telegram:close-abandoned closes as failed', function (): void {
    TelegramUpdate::factory()->processing()->create(['update_id' => 31]);
    TelegramUpdate::factory()->create(['update_id' => 32, 'status' => TelegramUpdateStatus::Received]);
    $this->travel(16)->minutes();

    $this->artisan('telegram:close-abandoned')->assertSuccessful();

    expect(app(BotMetrics::class)->read('telegram_updates_processed_total'))->toBe(['result=failed,type=message' => 2]);
});

it('counts nothing when the done write finds the row moved on by the processor', function (): void {
    Queue::fake();
    $factory = new UpdateFactory;
    $update = $factory->text();
    $factory->post($update)->assertOk();
    app()->instance(UpdateProcessor::class, new class implements UpdateProcessor
    {
        public function process(array $update, TelegramUpdate $row): void
        {
            TelegramUpdate::query()->whereKey($row->id)->update(['status' => TelegramUpdateStatus::Failed->value]);
        }

        public function failed(array $update, TelegramUpdate $row, Throwable $e): void {}
    });

    app()->call([new ProcessTelegramUpdateJob(123456789, $update['update_id']), 'handle']);

    expect(TelegramUpdate::query()->sole()->status)->toBe(TelegramUpdateStatus::Failed)
        ->and(app(BotMetrics::class)->read('telegram_updates_processed_total'))->toBe([]);
});

it('stores a histogram the same way in both drivers: one bucket per duration and the sum in milliseconds', function (): void {
    $connection = fakeRedisConnection();
    Redis::shouldReceive('connection')->andReturn($connection);
    $array = new ArrayBotMetrics;
    $redis = new RedisBotMetrics;

    foreach ([$array, $redis] as $metrics) {
        // On a bound, between two, above the last one, and below zero (two clocks that disagree).
        foreach ([0.2, 0.201, 6.0, -1.0] as $seconds) {
            $metrics->observe('webhook_ack_seconds', $seconds);
        }

        $metrics->observe('delivery_match_to_push_seconds', 45, ['type' => 'instant']);
    }

    expect($redis->read('webhook_ack_seconds'))->toBe($array->read('webhook_ack_seconds'))
        ->and($redis->read('webhook_ack_seconds'))->toEqual(['_|le=0.01' => 1, '_|le=0.2' => 1, '_|le=0.3' => 1, '_|le=+Inf' => 1, '_|sum' => 6401])
        ->and($redis->read('delivery_match_to_push_seconds'))->toBe($array->read('delivery_match_to_push_seconds'))
        ->and($redis->read('delivery_match_to_push_seconds'))->toBe(['type=instant|le=60' => 1, 'type=instant|sum' => 45_000]);
});

it('refuses to observe a metric that is no histogram, or a label that is not allowed, before Redis is asked', function (string $metric, array $labels): void {
    Redis::shouldReceive('connection')->never();

    expect(fn () => (new ArrayBotMetrics)->observe($metric, 1.0, $labels))->toThrow(InvalidArgumentException::class)
        ->and(fn () => (new RedisBotMetrics)->observe($metric, 1.0, $labels))->toThrow(InvalidArgumentException::class);
})->with([
    'a counter' => ['webhook_requests_total', []],
    'a metric outside the catalogue' => ['not_in_the_catalogue_seconds', []],
    'a chat id' => ['delivery_match_to_push_seconds', ['type' => (string) UpdateFactory::FIRST_USER_ID]],
]);

it('observes the acknowledgement time of every webhook answer once, a refusal too, for each bot apart', function (): void {
    Queue::fake();
    config([
        'telegram.support.token' => UpdateFactory::SUPPORT_TOKEN,
        'telegram.support.webhook_secret' => UpdateFactory::SUPPORT_SECRET,
        'telegram.support.webhook_url' => UpdateFactory::SUPPORT_URL,
        'telegram.support.username' => 'homi_support_test',
    ]);
    $factory = new UpdateFactory;
    $observed = fn (string $metric): int => array_sum(array_filter(
        app(BotMetrics::class)->read($metric),
        fn (string $field): bool => str_contains($field, '|le='),
        ARRAY_FILTER_USE_KEY,
    ));

    $factory->post($factory->text())->assertOk();
    $factory->post($factory->text(), 'wrong-secret-wrong-secret-wrong-secret')->assertForbidden();
    $factory->postSupport($factory->text())->assertOk();

    expect($observed('webhook_ack_seconds'))->toBe(2)
        ->and($observed('support_webhook_ack_seconds'))->toBe(1);
});
