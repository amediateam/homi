<?php

use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\TelegramUpdate;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Updates\UpdateProcessor;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\RecordingUpdateProcessor;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-50, "Feature — TelegramHealthTest" (KV-TG-059): `telegram:health` checks the token, the username, the webhook's
 * URL, update types, last error and backlog, and the ledger's stuck rows, with `getMe` and `getWebhookInfo` only; it
 * sets the gauges, logs one `telegram.health.failed` record without a secret when a check fails, and exits 1. Its
 * "stuck" agrees with the job's window and `telegram:close-abandoned`. Row 15 checks the job's counters.
 */

const HEALTH_TOKEN = '123456789:TEST-homi-synthetic-token';

const HEALTH_SECRET = 'test-webhook-secret-0123456789-ABCDEFGHIJ';

beforeEach(function (): void {
    $this->api = FakeBotApi::install();
    $this->logged = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $record): void {
        $this->logged[] = ['level' => $record->level, 'message' => $record->message, 'context' => $record->context];
    });
});

afterEach(function (): void {
    app()['env'] = 'testing';
});

/**
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: string}
 */
function healthCommand(array $options = []): array
{
    $code = Artisan::call('telegram:health', $options);

    return [$code, Artisan::output()];
}

/** @param  array<string, mixed>  $overrides */
function webhookInfo(array $overrides = []): array
{
    return FakeBotApi::ok(array_merge([
        'url' => 'https://hook.homi.test/telegram/webhook',
        'has_custom_certificate' => false,
        'pending_update_count' => 0,
        'max_connections' => 40,
        'allowed_updates' => ['message', 'callback_query', 'my_chat_member'],
    ], $overrides));
}

function gauge(string $name): int|float|null
{
    return app(BotMetrics::class)->read($name)['_'] ?? null;
}

/** @return list<array{level: string, message: string, context: array<string, mixed>}> */
function healthFailures(): array
{
    return array_values(array_filter(test()->logged->getArrayCopy(), fn (array $record): bool => $record['message'] === 'telegram.health.failed'));
}

it('passes when the bot, the webhook and the ledger are healthy, and sets every gauge', function (): void {
    [$code, $output] = healthCommand();

    expect($code)->toBe(0)
        ->and($output)->not->toContain('FAIL')
        ->and(gauge('telegram_webhook_url_ok'))->toBe(1)
        ->and(gauge('telegram_webhook_allowed_updates_ok'))->toBe(1)
        ->and(gauge('telegram_webhook_pending_updates'))->toBe(0)
        ->and(gauge('telegram_webhook_last_error_age_seconds'))->toBe(-1)
        ->and(gauge('telegram_updates_stuck'))->toBe(0)
        ->and(gauge('telegram_health_last_run_timestamp'))->toBe(now()->getTimestamp())
        ->and(healthFailures())->toBe([]);
});

it('fails each webhook check with its gauge', function (array $info, string $check, string $gauge, int $value): void {
    $this->api->answer('getWebhookInfo', webhookInfo($info));

    [$code, $output] = healthCommand();

    expect($code)->toBe(1)
        ->and($output)->toMatch("/{$check}\\s.*FAIL/")
        ->and(gauge($gauge))->toBe($value)
        ->and(healthFailures())->toHaveCount(1)
        ->and(healthFailures()[0]['level'])->toBe('error')
        ->and(healthFailures()[0]['context']['failed'])->toBe([$check]);
})->with([
    'another URL' => [['url' => 'https://hook.example.dev/telegram/webhook'], 'url', 'telegram_webhook_url_ok', 0],
    'no URL' => [['url' => ''], 'url', 'telegram_webhook_url_ok', 0],
    'pending 150' => [['pending_update_count' => 150], 'pending', 'telegram_webhook_pending_updates', 150],
    'edited_message among the types' => [['allowed_updates' => ['message', 'edited_message', 'callback_query', 'my_chat_member']], 'allowed_updates', 'telegram_webhook_allowed_updates_ok', 0],
    'no types (Telegram\'s default)' => [['allowed_updates' => null], 'allowed_updates', 'telegram_webhook_allowed_updates_ok', 0],
]);

it('fails the username check when getMe names another bot', function (): void {
    $this->api->answer('getMe', FakeBotApi::ok(['id' => 123456789, 'is_bot' => true, 'first_name' => 'Other', 'username' => 'another_test_bot']));

    [$code, $output] = healthCommand();

    expect($code)->toBe(1)
        ->and($output)->toMatch('/username\s.*FAIL/')
        ->and(healthFailures()[0]['context']['failed'])->toBe(['username']);
});

it('fails on a new webhook error once, then passes while the error stays the same', function (): void {
    $this->freezeTime();
    [$first] = healthCommand();

    $this->api->answer('getWebhookInfo', webhookInfo(['last_error_date' => now()->subMinutes(2)->getTimestamp(), 'last_error_message' => 'Wrong response from the webhook: 500 Internal Server Error']));
    [$second, $output] = healthCommand();
    $age = gauge('telegram_webhook_last_error_age_seconds');

    $this->api->answer('getWebhookInfo', webhookInfo(['last_error_date' => now()->subMinutes(2)->getTimestamp()]));
    [$third] = healthCommand();

    expect($first)->toBe(0)
        ->and($second)->toBe(1)
        ->and($output)->toMatch('/last_error\s.*FAIL/')
        ->and($age)->toBe(120)
        ->and($third)->toBe(0)
        ->and(gauge('telegram_webhook_last_error_age_seconds'))->toBe(120);
});

it('reports a row processing for 11 minutes as stuck, not one of 9, and agrees with telegram:close-abandoned', function (): void {
    $row = TelegramUpdate::factory()->processing()->create(['update_id' => 41]);

    $this->travel(9)->minutes();
    [$nine] = healthCommand();
    $atNine = gauge('telegram_updates_stuck');

    $this->travel(2)->minutes();
    [$eleven, $output] = healthCommand();
    $atEleven = gauge('telegram_updates_stuck');

    $this->travel(5)->minutes();
    $this->artisan('telegram:close-abandoned')->assertSuccessful();
    [$sixteen] = healthCommand();

    expect($nine)->toBe(0)
        ->and($atNine)->toBe(0)
        ->and($eleven)->toBe(1)
        ->and($atEleven)->toBe(1)
        ->and($output)->toMatch('/stuck\s.*FAIL/')
        ->and($row->refresh()->status)->toBe(TelegramUpdateStatus::Failed)
        ->and($sixteen)->toBe(0)
        ->and(gauge('telegram_updates_stuck'))->toBe(0);
});

it('counts a row still received after the job window as stuck too, and not a fresh one', function (): void {
    TelegramUpdate::factory()->create(['update_id' => 42, 'status' => TelegramUpdateStatus::Received]);
    $this->travel(11)->minutes();
    TelegramUpdate::factory()->create(['update_id' => 43, 'status' => TelegramUpdateStatus::Received]);

    [$code] = healthCommand();

    expect($code)->toBe(1)
        ->and(gauge('telegram_updates_stuck'))->toBe(1);
});

it('reports an invalid token as token_invalid and checks nothing more at Telegram', function (): void {
    $this->api->answer('getMe', FakeBotApi::unauthorized());

    [$code, $output] = healthCommand(['--json' => true]);
    $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

    expect($code)->toBe(1)
        ->and($result['checks']['token'])->toBe(['ok' => false, 'detail' => 'token_invalid'])
        ->and($result['ok'])->toBeFalse()
        ->and($this->api->methods())->toBe(['getMe']);
});

it('fails without updating the last-run time when the Bot API cannot be reached', function (): void {
    config(['telegram.http.retries' => 0]);
    $this->api->answer('getMe', FakeBotApi::connectionFailure());

    [$code, $output] = healthCommand();

    expect($code)->toBe(1)
        ->and($output)->toMatch('/token\s.*FAIL.*unreachable/')
        ->and(gauge('telegram_health_last_run_timestamp'))->toBeNull()
        ->and(gauge('telegram_updates_stuck'))->toBe(0)
        ->and(healthFailures())->toHaveCount(1);

    $this->api->answer('getWebhookInfo', FakeBotApi::serverError(), FakeBotApi::serverError(), FakeBotApi::serverError());
    [$again] = healthCommand();

    expect($again)->toBe(1)
        ->and(gauge('telegram_health_last_run_timestamp'))->toBeNull();
});

it('prints valid JSON with the listed fields and no token or secret with --json', function (): void {
    $this->api->answer('getWebhookInfo', webhookInfo(['pending_update_count' => 3, 'last_error_message' => 'bot'.HEALTH_TOKEN.' '.HEALTH_SECRET]));

    [$code, $output] = healthCommand(['--json' => true]);
    $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

    expect($code)->toBe(0)
        ->and($result)->toHaveKeys(['ok', 'checks', 'failed', 'pending_update_count', 'last_error_age_seconds', 'stuck_updates', 'checked_at'])
        ->and(array_keys($result['checks']))->toBe(['token', 'username', 'url', 'allowed_updates', 'last_error', 'pending', 'stuck'])
        ->and($result['pending_update_count'])->toBe(3)
        ->and($result['failed'])->toBe([])
        ->and($output)->not->toContain('TEST-homi-synthetic-token')
        ->and($output)->not->toContain(HEALTH_SECRET);
});

it('sends only getMe and getWebhookInfo, in production too, and logs no token or secret', function (string $environment): void {
    app()['env'] = $environment;
    $this->api->answer('getWebhookInfo', webhookInfo(['url' => 'https://hook.example.dev/x', 'pending_update_count' => 500]));

    [$code, $output] = healthCommand();
    healthCommand(['--json' => true]);
    $logged = json_encode($this->logged->getArrayCopy());

    expect($code)->toBe(1)
        ->and($this->api->methods())->toBe(['getMe', 'getWebhookInfo', 'getMe', 'getWebhookInfo'])
        ->and($output)->not->toContain('TEST-homi-synthetic-token')
        ->and($output)->not->toContain(HEALTH_SECRET)
        ->and($logged)->not->toContain('TEST-homi-synthetic-token')
        ->and($logged)->not->toContain(HEALTH_SECRET)
        ->and($logged)->not->toContain('hook.example.dev');
})->with(['production', 'staging', 'local']);

it('is scheduled every five minutes on staging and production, on one server, without overlapping', function (): void {
    $events = collect(app(Schedule::class)->events());
    $health = $events->first(fn ($event): bool => str_contains((string) $event->command, 'telegram:health'));
    $prune = $events->first(fn ($event): bool => str_contains((string) $event->command, 'model:prune'));

    expect($health)->not->toBeNull()
        ->and($health->expression)->toBe('*/5 * * * *')
        ->and($health->environments)->toBe(['staging', 'production'])
        ->and($health->onOneServer)->toBeTrue()
        ->and($health->withoutOverlapping)->toBeTrue()
        ->and($prune->onOneServer)->toBeTrue()
        ->and($prune->withoutOverlapping)->toBeTrue();
});

it('counts the job: three updates, one fails, gives done 2 and failed 1', function (): void {
    Queue::fake();
    $factory = new UpdateFactory;
    $updates = [$factory->text(), $factory->text('second'), $factory->text('third')];
    $processor = new RecordingUpdateProcessor;
    app()->instance(UpdateProcessor::class, $processor);

    foreach ($updates as $update) {
        $factory->post($update)->assertOk();
    }

    foreach ($updates as $i => $update) {
        $job = new ProcessTelegramUpdateJob(123456789, $update['update_id']);
        $processor->failures = $i === 1 ? 1 : 0;

        try {
            app()->call([$job, 'handle']);
        } catch (Throwable $e) {
            $job->failed($e);
        }
    }

    expect(app(BotMetrics::class)->read('telegram_updates_processed_total'))->toBe([
        'result=done,type=message' => 2,
        'result=failed,type=message' => 1,
    ]);
});
