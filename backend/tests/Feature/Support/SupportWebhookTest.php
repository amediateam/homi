<?php

use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\TelegramUpdate;
use App\Providers\AppServiceProvider;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Support\SupportUpdateProcessor;
use App\Telegram\Updates\Contracts\ContactInterceptor;
use App\Telegram\Updates\UpdateProcessor;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\RecordingUpdateProcessor;
use Tests\Support\Telegram\UpdateFactory;

const SUPPORT_BOT_ID = 987654321;
const SUPPORT_TEST_TOKEN = '987654321:TEST-homi-support-token';
const SUPPORT_TEST_SECRET = 'support-webhook-synthetic-secret-123456';
const SUPPORT_TEST_URL = 'https://hook.homi.test/telegram/support/webhook';

beforeEach(function (): void {
    config([
        'telegram.support.token' => SUPPORT_TEST_TOKEN,
        'telegram.support.webhook_secret' => SUPPORT_TEST_SECRET,
        'telegram.support.webhook_url' => SUPPORT_TEST_URL,
        'telegram.support.username' => 'homi_support_test',
    ]);
    Queue::fake();
    $this->updates = new UpdateFactory;
});

it('registers support on the hook host and refuses it before the ledger with any credential missing', function (string $key): void {
    config(['telegram.support.'.$key => '']);
    expect(parse_url(route('hooks.telegram.support'), PHP_URL_HOST))->toBe(UpdateFactory::HOST);
    $this->updates->postSupport($this->updates->text())->assertForbidden();
    $this->updates->postSupport($this->updates->text(), host: 'api.homi.test')->assertNotFound();
    $this->assertDatabaseCount('telegram_updates', 0);
    Queue::assertNothingPushed();
})->with(['token', 'webhook_secret', 'webhook_url']);

it('isolates both current and previous secrets including expiry', function (): void {
    $this->freezeTime();
    $oldMain = str_repeat('m', 32);
    $oldSupport = str_repeat('s', 32);
    config([
        'telegram.webhook.secret_previous' => $oldMain,
        'telegram.webhook.secret_rotated_at' => now()->subSeconds(299)->toIso8601String(),
        'telegram.support.webhook_secret_previous' => $oldSupport,
        'telegram.support.secret_rotated_at' => now()->subSeconds(299)->toIso8601String(),
    ]);
    $update = $this->updates->text();
    foreach ([UpdateFactory::SECRET, $oldMain] as $secret) {
        $this->updates->postSupport($update, $secret)->assertForbidden();
        $this->updates->post($update, $secret)->assertOk();
    }
    foreach ([SUPPORT_TEST_SECRET, $oldSupport] as $secret) {
        $this->updates->post($update, $secret)->assertForbidden();
        $this->updates->postSupport($update, $secret)->assertOk();
    }
    $this->travel(1)->second();
    $this->updates->post($update, $oldMain)->assertForbidden();
    $this->updates->postSupport($update, $oldSupport)->assertForbidden();
});

it('deduplicates and reports each bot in its own series', function (): void {
    $update = $this->updates->text();
    $this->updates->post($update)->assertExactJson(['ok' => true]);
    $this->updates->postSupport($update)->assertExactJson(['ok' => true]);
    $this->updates->post($update)->assertExactJson(['ok' => true, 'duplicate' => true]);
    $this->updates->postSupport($update)->assertExactJson(['ok' => true, 'duplicate' => true]);

    expect(TelegramUpdate::query()->orderBy('bot_id')->pluck('bot_id')->all())->toBe([123456789, SUPPORT_BOT_ID]);
    $metrics = app(BotMetrics::class);
    expect($metrics->read('webhook_requests_total'))->toBe(['status=200' => 2])
        ->and($metrics->read('support_webhook_requests_total'))->toBe(['status=200' => 2])
        ->and($metrics->read('telegram_updates_processed_total'))->toBe(['result=duplicate,type=message' => 1])
        ->and($metrics->read('support_updates_processed_total'))->toBe(['result=duplicate,type=message' => 1]);
});

it('shares the body cap and separates the throttle buckets', function (): void {
    config(['telegram.webhook.rate_limit' => 1, 'telegram.webhook.max_body_bytes' => 128]);
    $this->updates->postSupport(str_repeat('a', 129))->assertStatus(413);
    $this->updates->postSupport('{}')->assertStatus(429);
    $this->updates->post('{}')->assertBadRequest();
    $this->assertDatabaseCount('telegram_updates', 0);
});

it('accepts only messages and membership changes, and skips the contact interceptor', function (): void {
    $this->mock(ContactInterceptor::class)->shouldNotReceive('intercept');
    $edited = $this->updates->text();
    $edited['edited_message'] = $edited['message'];
    unset($edited['message']);

    $this->updates->postSupport($edited)->assertOk();
    $this->updates->postSupport($this->updates->callback())->assertOk();
    $this->updates->postSupport($this->updates->contact())->assertOk();
    $membership = $this->updates->chatMember();
    $this->updates->postSupport([
        'update_id' => $membership['update_id'],
        'my_chat_member' => $membership['chat_member'],
    ])->assertOk();
    expect(TelegramUpdate::query()->orderBy('id')->pluck('update_type')->all())->toBe(['message', 'my_chat_member']);
});

it('encrypts only allow-listed support message fields', function (): void {
    $update = $this->updates->text('Message contents');
    unset($update['message']['text']);
    $update['message']['photo'] = [['file_id' => 'sensitive-file-id', 'width' => 50]];
    $update['message']['caption'] = 'Sensitive caption';
    $update['message']['reply_to_message'] = ['message_id' => 17, 'text' => 'Sensitive reply'];
    $this->updates->postSupport($update)->assertOk();
    $command = $this->updates->command('/start', 'l_51358');
    $this->updates->postSupport($command)->assertOk();
    $extraText = $this->updates->command('/start', 'private unstructured text');
    $this->updates->postSupport($extraText)->assertOk();

    $rows = TelegramUpdate::query()->orderBy('id')->get();
    expect($rows[0]->from_user_id)->toBeNull()
        ->and($rows[0]->payload)->toBe([
            'update_id' => $update['update_id'],
            'message' => ['chat' => ['id' => UpdateFactory::FIRST_USER_ID], 'message_id' => 1, 'reply_to_message' => ['message_id' => 17], 'kind' => 'photo'],
        ])->and($rows[1]->payload['message'])->toMatchArray(['command' => 'start', 'argument' => 'l_51358'])
        ->and($rows[2]->payload['message'])->not->toHaveKey('argument');
});

it('dispatches support in handle and failed while the main processor stays separate', function (): void {
    $main = new RecordingUpdateProcessor;
    app()->instance(UpdateProcessor::class, $main);
    $support = $this->mock(SupportUpdateProcessor::class);
    $support->shouldReceive('process')->once()->withArgs(fn (array $update, TelegramUpdate $row): bool => $row->bot_id === SUPPORT_BOT_ID);
    $support->shouldReceive('failed')->once()->withArgs(fn (array $update, TelegramUpdate $row, Throwable $e): bool => $row->bot_id === SUPPORT_BOT_ID);
    $first = $this->updates->text();
    $second = $this->updates->text();
    $this->updates->post($first)->assertOk();
    $this->updates->postSupport($first)->assertOk();
    $this->updates->postSupport($second)->assertOk();

    app()->call([new ProcessTelegramUpdateJob(SUPPORT_BOT_ID, $first['update_id']), 'handle']);
    (new ProcessTelegramUpdateJob(SUPPORT_BOT_ID, $second['update_id']))->failed(new RuntimeException('failed'));
    app()->call([new ProcessTelegramUpdateJob(123456789, $first['update_id']), 'handle']);

    expect($main->updateIds())->toBe([$first['update_id']])->and($main->failedCalls)->toBe([])
        ->and(app(BotMetrics::class)->read('support_updates_processed_total'))->toBe(['result=done,type=message' => 1, 'result=failed,type=message' => 1]);
});

it('completes a support job without sending anything', function (): void {
    $api = FakeBotApi::install();
    $update = $this->updates->text();
    $this->updates->postSupport($update)->assertOk();
    app()->call([new ProcessTelegramUpdateJob(SUPPORT_BOT_ID, $update['update_id']), 'handle']);

    expect(TelegramUpdate::query()->sole()->status)->toBe(TelegramUpdateStatus::Done)
        ->and($api->calls())->toBe([]);
});

it('does not process an accepted support update as main if the id is reassigned', function (): void {
    $main = new RecordingUpdateProcessor;
    app()->instance(UpdateProcessor::class, $main);
    $update = $this->updates->text();
    $this->updates->postSupport($update)->assertOk();
    $job = Queue::pushed(ProcessTelegramUpdateJob::class)->sole();
    config(['telegram.support.token' => '', 'telegram.bot.token' => SUPPORT_TEST_TOKEN]);

    app()->call([unserialize(serialize($job)), 'handle']);

    expect($main->updateIds())->toBe([])
        ->and(TelegramUpdate::query()->sole()->error)->toBe('unknown_bot');
});

it('fails and redacts an unknown bot row through either job entry point', function (string $entry): void {
    $row = TelegramUpdate::factory()->create(['bot_id' => 111222333]);
    $job = new ProcessTelegramUpdateJob($row->bot_id, $row->update_id);
    if ($entry === 'handle') {
        app()->call([$job, 'handle']);
    } else {
        $job->failed(null);
    }

    expect($row->fresh()->status)->toBe(TelegramUpdateStatus::Failed)
        ->and($row->fresh()->error)->toBe('unknown_bot')
        ->and($row->fresh()->payload)->toBe(['update_id' => $row->update_id]);
})->with(['handle', 'failed']);

it('rejects invalid active support configuration at boot', function (string $key, mixed $value, string $error): void {
    config(['telegram.support.'.$key => $value]);
    expect(fn () => app()->getProvider(AppServiceProvider::class)->boot())->toThrow(LogicException::class, $error);
})->with([
    'host' => ['webhook_url', 'https://elsewhere.test/telegram/support/webhook', 'TELEGRAM_SUPPORT_WEBHOOK_URL'],
    'path' => ['webhook_url', 'https://hook.homi.test/telegram/webhook', 'TELEGRAM_SUPPORT_WEBHOOK_URL'],
    'short secret' => ['webhook_secret', str_repeat('s', 31), 'TELEGRAM_SUPPORT_WEBHOOK_SECRET'],
    'long secret' => ['webhook_secret', str_repeat('s', 257), 'TELEGRAM_SUPPORT_WEBHOOK_SECRET'],
    'same secret' => ['webhook_secret', UpdateFactory::SECRET, 'different webhook secrets'],
    'support previous secret equals main current' => ['webhook_secret_previous', UpdateFactory::SECRET, 'different webhook secrets'],
    'same id' => ['token', '123456789:different-synthetic-token', 'different bot ids'],
    'malformed token' => ['token', 'synthetic-token-without-id', 'TELEGRAM_SUPPORT_BOT_TOKEN'],
    'operators' => ['operator_ids', range(1, 11), 'TELEGRAM_SUPPORT_OPERATOR_IDS'],
]);

it('skips validation for inactive support', function (): void {
    config(['telegram.support.token' => '', 'telegram.support.webhook_secret' => 'short', 'telegram.support.operator_ids' => range(1, 11)]);
    app()->getProvider(AppServiceProvider::class)->boot();
    $this->updates->postSupport($this->updates->text())->assertForbidden();
});
