<?php

use App\Exceptions\Delivery\SendDeferred;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\TelegramUpdate;
use App\Services\Delivery\DeliveryPause;
use App\Services\Delivery\TelegramPacer;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\Exceptions\ServerError;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

beforeEach(function (): void {
    config([
        'telegram.support.token' => '987654321:TEST-homi-support-token',
        'telegram.support.webhook_secret' => 'support-webhook-synthetic-secret-123456',
        'telegram.support.webhook_secret_previous' => 'support-webhook-previous-secret-123456',
        'telegram.support.webhook_url' => 'https://hook.homi.test/telegram/support/webhook',
        'telegram.support.username' => 'homi_support_test',
    ]);
    $this->api = FakeBotApi::install();
});

it('keeps the client and bot selector across copies and reads the token at call time', function (): void {
    $bot = TelegramBot::fromConfig('support');
    $client = $bot->client()->withoutRetries();
    $serializedBot = serialize($bot);
    $serializedClient = serialize($client);
    config(['telegram.support.token' => '876543219:new-synthetic-support-token']);

    expect($serializedBot.$serializedClient)->not->toContain('TEST-homi-support-token')
        ->and((clone $bot)->getMe()['id'])->toBe(876543219)
        ->and(unserialize($serializedBot)->getMe()['id'])->toBe(876543219)
        ->and((clone $client)->call('getMe')['id'])->toBe(876543219)
        ->and(unserialize($serializedClient)->call('getMe')['id'])->toBe(876543219)
        ->and(app(TelegramBot::class)->getMe()['id'])->toBe(123456789)
        ->and($this->api->bots())->toBe(['support', 'support', 'support', 'support', 'main']);
});

it('copies a message, classifies an unreachable destination and counts the selected bot sends', function (): void {
    $bot = TelegramBot::fromConfig('support');
    expect($bot->copyMessage(20_000_001, 10_000_001, 42))->toBe(1001)
        ->and($this->api->calls()[0])->toBe(['copyMessage', ['chat_id' => 20_000_001, 'from_chat_id' => 10_000_001, 'message_id' => 42]]);
    $this->api->answer('copyMessage', FakeBotApi::error(400, 'Bad Request: chat not found: private text and 20000002'));

    try {
        $bot->copyMessage(20_000_002, 10_000_001, 42);
        test()->fail('Expected an unreachable destination.');
    } catch (ChatUnreachable $failure) {
        expect($failure->getMessage())->toContain('destination is unreachable')
            ->not->toContain('chat not found', 'private text', '20000002');
    }
    $metrics = app(BotMetrics::class);
    expect($metrics->read('support_send_total'))->toEqual(['method=copyMessage,result=400' => 1, 'method=copyMessage,result=ok' => 1])
        ->and($metrics->read('telegram_send_total'))->toBe([]);
});

it('does not retry a support copy after an ambiguous upstream failure', function (): void {
    $this->api->answer('copyMessage', FakeBotApi::serverError());
    $bot = TelegramBot::fromConfig('support');

    expect(fn () => $bot->copyMessage(20_000_001, 10_000_001, 42))->toThrow(ServerError::class)
        ->and($this->api->methods())->toBe(['copyMessage']);
});

it('paces support sends in separate buckets and ignores the delivery pause', function (): void {
    $this->freezeTime();
    config(['telegram.pacing.global_per_second' => 1]);
    $pacer = app(TelegramPacer::class);
    expect($pacer->reserve(20_000_001)->allowed)->toBeTrue();
    app(DeliveryPause::class)->on();
    expect($pacer->blocked()?->cause)->toBe('paused');
    $bot = TelegramBot::fromConfig('support');
    expect($bot->copyMessage(20_000_001, 10_000_001, 42))->toBe(1001)
        ->and(fn () => $bot->copyMessage(20_000_002, 10_000_001, 43))->toThrow(SendDeferred::class);
    $this->travel(1)->second();
    expect($bot->copyMessage(20_000_001, 10_000_001, 43))->toBe(1002)
        ->and($this->api->bots())->toBe(['support', 'support']);
});

it('sets the support webhook with its own settings and checks per-bot ledger health', function (): void {
    $this->artisan('telegram:webhook', ['action' => 'set', '--bot' => 'support'])->assertSuccessful();
    expect($this->api->calls()[0][1])->toMatchArray([
        'url' => 'https://hook.homi.test/telegram/support/webhook',
        'secret_token' => config('telegram.support.webhook_secret'),
        'allowed_updates' => ['message', 'my_chat_member'],
    ]);
    TelegramUpdate::factory()->create(['bot_id' => 987654321, 'created_at' => now()->subMinutes(16)]);
    TelegramUpdate::factory()->count(2)->create(['bot_id' => 123456789, 'created_at' => now()->subMinutes(16)]);

    expect(Artisan::call('telegram:health', ['--json' => true]))->toBe(1)
        ->and(json_decode(Artisan::output(), true)['stuck_updates'])->toBe(2)
        ->and(Artisan::call('telegram:health', ['--bot' => 'support', '--json' => true]))->toBe(1)
        ->and(json_decode(Artisan::output(), true)['failed'])->toBe(['stuck']);
    $metrics = app(BotMetrics::class);
    expect($metrics->read('telegram_updates_stuck'))->toBe(['_' => 2])
        ->and($metrics->read('support_updates_stuck'))->toBe(['_' => 1])
        ->and($metrics->read('support_health_last_run_timestamp'))->toHaveKey('_')
        ->and($this->api->bots())->toBe(['support', 'main', 'main', 'support', 'support']);
    $this->artisan('telegram:close-abandoned')->expectsOutput('main: 2')->expectsOutput('support: 1')->assertSuccessful();
});

it('schedules support health only when the bot is active and accepts an unpublished username', function (): void {
    config(['telegram.support.username' => null]);
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, 'telegram:health') && str_contains((string) $event->command, '--bot'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/5 * * * *')
        ->and($event->environments)->toBe(['staging', 'production'])
        ->and($event->filtersPass(app()))->toBeTrue();
    $this->artisan('telegram:health', ['--bot' => 'support'])->assertSuccessful();

    config(['telegram.support.token' => '']);
    expect($event->filtersPass(app()))->toBeFalse();
});

it('skips health without a complete support configuration and rejects a bad selector', function (): void {
    config(['telegram.support.webhook_url' => '']);
    $this->artisan('telegram:health', ['--bot' => 'support'])->assertSuccessful();
    $this->artisan('telegram:health', ['--bot' => 'unknown'])->assertFailed();
    $this->artisan('telegram:webhook', ['action' => 'info', '--bot' => 'unknown'])->assertFailed();
    expect($this->api->calls())->toBe([]);
});

it('hides support requests and sensitive fields and credentials in diagnostics', function (): void {
    config(['telescope.record_all' => true]);
    $token = config('telegram.support.token');
    $secret = config('telegram.support.webhook_secret');
    $previous = config('telegram.support.webhook_secret_previous');
    $id = (string) UpdateFactory::FIRST_USER_ID;
    $kept = fn (IncomingEntry $entry): bool => collect(Telescope::$filterUsing)->every(fn (callable $filter): bool => $filter($entry));

    foreach ([200, 500] as $status) {
        expect($kept(IncomingEntry::make([
            'uri' => '/telegram/support/webhook', 'response_status' => $status,
            'headers' => ['x-telegram-bot-api-secret-token' => [$secret]],
            'payload' => ['message' => ['chat' => ['id' => $id], 'text' => 'Sensitive text']],
        ])->type(EntryType::REQUEST)))->toBeFalse();
    }

    foreach (['telegram_chat_id', 'operator_chat_id'] as $column) {
        expect($kept(IncomingEntry::make(['sql' => "select {$column} where id = {$id}"])->type(EntryType::QUERY)))->toBeFalse();
    }

    foreach ([$token, rawurlencode($token), $secret, $previous] as $credential) {
        expect($kept(IncomingEntry::make(['message' => 'Failed with '.$credential])->type(EntryType::EXCEPTION)))->toBeFalse();
        $diagnostic = "Credentials {$credential} for {$id}";
        expect(TelegramException::scrub($diagnostic))->not->toContain($credential, $id)
            ->and(ProcessTelegramUpdateJob::describe(new RuntimeException($diagnostic)))->not->toContain($credential, $id);
    }
});
