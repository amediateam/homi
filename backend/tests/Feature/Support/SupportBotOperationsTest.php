<?php

use App\Enums\TelegramUpdateStatus;
use App\Exceptions\Delivery\SendDeferred;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\TelegramUpdate;
use App\Services\Delivery\DeliveryPause;
use App\Services\Delivery\TelegramPacer;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\Exceptions\ServerError;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramException;
use App\Telegram\Support\SupportUpdateProcessor;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
        ->and($this->api->bots())->toBe(['support', 'support', 'support', 'support', 'main'])
        ->and(fn () => TelegramBot::fromConfig('invalid'))->toThrow(InvalidArgumentException::class);
});

it('copies a message, validates its message_id, classifies chat not found and counts the selected bot sends', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $record) use (&$logged): void {
        $logged[] = $record->message.' '.json_encode($record->context);
    });

    $bot = TelegramBot::fromConfig('support');
    expect($bot->copyMessage(20_000_001, 10_000_001, 42))->toBe(1001)
        ->and($this->api->calls()[0])->toBe(['copyMessage', ['chat_id' => 20_000_001, 'from_chat_id' => 10_000_001, 'message_id' => 42]]);

    foreach ([[], ['message_id' => 0], ['message_id' => '5'], true] as $i => $badAnswer) {
        $this->api->answer('copyMessage', FakeBotApi::ok($badAnswer));
        expect(fn () => $bot->copyMessage(20_000_010 + $i, 10_000_001, 42))->toThrow(TelegramException::class);
    }

    $this->api->answer('copyMessage', FakeBotApi::error(400, 'Bad Request: chat not found: private text and 20000002'));
    try {
        $bot->copyMessage(20_000_002, 10_000_001, 42);
        test()->fail('Expected an unreachable destination.');
    } catch (ChatUnreachable $failure) {
        expect($failure->getMessage())->toContain('destination is unreachable')
            ->not->toContain('chat not found', 'private text', '20000002');
    }

    $this->api->answer('sendMessage', FakeBotApi::error(400, 'Bad Request: chat not found: operator never started'));
    try {
        $bot->sendMessage(['chat_id' => 20_000_004, 'text' => 'Header']);
        test()->fail('Expected an unreachable destination.');
    } catch (ChatUnreachable $failure) {
        expect($failure->getMessage())->toContain('destination is unreachable')
            ->not->toContain('chat not found', 'operator never started');
    }

    // Main sendMessage keeps WP-50 BadRequest classification unchanged.
    $this->api->answer('sendMessage', FakeBotApi::error(400, 'Bad Request: chat not found'));
    expect(fn () => app(TelegramBot::class)->sendMessage(['chat_id' => 10_000_001, 'text' => 'hi']))->toThrow(BadRequest::class)
        ->and(implode("\n", $logged))->not->toContain('chat not found');

    $metrics = app(BotMetrics::class);
    expect($metrics->read('support_send_total'))->toEqual([
        'method=copyMessage,result=400' => 1,
        'method=copyMessage,result=ok' => 5,
        'method=sendMessage,result=400' => 1,
    ])->and($metrics->read('telegram_send_total'))->toBe(['method=sendMessage,result=400' => 1]);
});

it('does not retry a support copy after an ambiguous upstream failure', function (): void {
    $this->api->answer('copyMessage', FakeBotApi::serverError());
    $bot = TelegramBot::fromConfig('support');

    expect(fn () => $bot->copyMessage(20_000_001, 10_000_001, 42))->toThrow(ServerError::class)
        ->and($this->api->methods())->toBe(['copyMessage']);
});

it('paces support sends in separate global and per-chat buckets and ignores the delivery pause', function (): void {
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
    config(['telegram.pacing.global_per_second' => 25]);
    expect($bot->copyMessage(20_000_001, 10_000_001, 43))->toBe(1002)
        ->and(fn () => $bot->copyMessage(20_000_001, 10_000_001, 44))->toThrow(SendDeferred::class)
        ->and($bot->copyMessage(20_000_002, 10_000_001, 44))->toBe(1003)
        ->and($this->api->bots())->toBe(['support', 'support', 'support'])
        ->and(app(BotMetrics::class)->read('support_send_deferred_total'))->toBe(['cause=chat' => 1, 'cause=global' => 1])
        ->and(app(BotMetrics::class)->read('telegram_send_deferred_total'))->toBe([]);
});

it('sets, inspects and deletes the support webhook with its own settings and checks per-bot ledger health and metrics', function (): void {
    $this->artisan('telegram:webhook', ['action' => 'set', '--bot' => 'support'])->assertSuccessful();
    expect($this->api->calls()[0][1])->toMatchArray([
        'url' => 'https://hook.homi.test/telegram/support/webhook',
        'secret_token' => config('telegram.support.webhook_secret'),
        'allowed_updates' => ['message', 'my_chat_member'],
    ]);

    $this->api->answer('getWebhookInfo', FakeBotApi::ok([
        'url' => 'https://hook.homi.test/telegram/support/webhook',
        'pending_update_count' => 2,
        'last_error_date' => 1_790_000_000,
        'last_error_message' => 'Sensitive Telegram error with '.config('telegram.support.webhook_secret'),
        'max_connections' => 40,
        'allowed_updates' => ['message', 'my_chat_member'],
    ]));
    expect(Artisan::call('telegram:webhook', ['action' => 'info', '--bot' => 'support']))->toBe(0);
    $infoOutput = Artisan::output();
    expect($infoOutput)->toContain('Reported by Telegram')
        ->not->toContain('Sensitive Telegram error', (string) config('telegram.support.webhook_secret'), (string) config('telegram.support.token'));

    $this->artisan('telegram:webhook', ['action' => 'delete', '--bot' => 'support'])->assertSuccessful();

    // Support webhook command still refuses wrong path, server hosts and production.
    config(['telegram.support.webhook_url' => 'https://hook.homi.test/telegram/webhook']);
    $this->artisan('telegram:webhook', ['action' => 'set', '--bot' => 'support'])->assertFailed();
    config(['telegram.support.webhook_url' => 'https://hook.homi.uz/telegram/support/webhook']);
    $this->artisan('telegram:webhook', ['action' => 'set', '--bot' => 'support'])->assertFailed();
    config(['telegram.support.webhook_url' => 'https://hook.homi.test/telegram/support/webhook']);
    app()['env'] = 'production';
    $this->artisan('telegram:webhook', ['action' => 'set', '--bot' => 'support'])->assertFailed();
    app()['env'] = 'testing';

    TelegramUpdate::factory()->create(['bot_id' => 987654321, 'created_at' => now()->subMinutes(16)]);
    TelegramUpdate::factory()->count(2)->create(['bot_id' => 123456789, 'created_at' => now()->subMinutes(16)]);
    $unknown = TelegramUpdate::factory()->create(['bot_id' => 111222333, 'created_at' => now()->subMinutes(16)]);

    expect(Artisan::call('telegram:health', ['--json' => true]))->toBe(1)
        ->and(json_decode(Artisan::output(), true)['stuck_updates'])->toBe(2)
        ->and(Artisan::call('telegram:health', ['--bot' => 'support', '--json' => true]))->toBe(1)
        ->and(json_decode(Artisan::output(), true)['failed'])->toBe(['stuck']);
    $metrics = app(BotMetrics::class);
    expect($metrics->read('telegram_updates_stuck'))->toBe(['_' => 2])
        ->and($metrics->read('telegram_webhook_url_ok'))->toBe(['_' => 1])
        ->and($metrics->read('telegram_webhook_allowed_updates_ok'))->toBe(['_' => 1])
        ->and($metrics->read('telegram_webhook_pending_updates'))->toBe(['_' => 0])
        ->and($metrics->read('telegram_webhook_last_error_age_seconds'))->toBe(['_' => -1])
        ->and($metrics->read('telegram_health_last_run_timestamp'))->toHaveKey('_')
        ->and($metrics->read('support_updates_stuck'))->toBe(['_' => 1])
        ->and($metrics->read('support_webhook_url_ok'))->toBe(['_' => 1])
        ->and($metrics->read('support_webhook_allowed_updates_ok'))->toBe(['_' => 1])
        ->and($metrics->read('support_webhook_pending_updates'))->toBe(['_' => 0])
        ->and($metrics->read('support_webhook_last_error_age_seconds'))->toBe(['_' => -1])
        ->and($metrics->read('support_health_last_run_timestamp'))->toHaveKey('_')
        ->and($this->api->bots())->toBe(['support', 'support', 'support', 'main', 'main', 'support', 'support']);
    $this->artisan('telegram:close-abandoned')
        ->expectsOutput('main: 2')
        ->expectsOutput('support: 1')
        ->expectsOutput('unknown: 1')
        ->assertSuccessful();
    expect($unknown->fresh()->payload)->toBe(['update_id' => $unknown->update_id])
        ->and($metrics->read('telegram_updates_processed_total'))->toBe(['result=failed,type=message' => 2])
        ->and($metrics->read('support_updates_processed_total'))->toBe(['result=failed,type=message' => 1]);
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
        expect($kept(IncomingEntry::make(['sql' => "select {$column} where id = {$id}"])->type(EntryType::QUERY)))->toBeFalse()
            ->and($kept(IncomingEntry::make(['message' => "SQL error on {$column} = {$id}"])->type(EntryType::EXCEPTION)))->toBeFalse()
            ->and($kept(IncomingEntry::make(['message' => "failed for {$column}={$id}"])->type(EntryType::LOG)))->toBeFalse()
            ->and($kept(IncomingEntry::make(['context' => [$column => $id]])->type(EntryType::LOG)))->toBeFalse();
    }

    expect($kept(IncomingEntry::make(['uri' => 'https://api.telegram.org/bot'.$token.'/copyMessage'])->type(EntryType::CLIENT_REQUEST)))->toBeFalse()
        ->and($kept(IncomingEntry::make(['key' => 'tg:pace:user:987654321:'.$id])->type(EntryType::CACHE)))->toBeFalse()
        ->and($kept(IncomingEntry::make(['command' => 'get homi-cache-tg:pace:user:987654321:'.$id])->type(EntryType::REDIS)))->toBeFalse();

    foreach ([$token, rawurlencode($token), rawurlencode(rawurlencode($token)), $secret, $previous] as $credential) {
        expect($kept(IncomingEntry::make(['message' => 'Failed with '.$credential])->type(EntryType::EXCEPTION)))->toBeFalse();
        $diagnostic = "Credentials {$credential} for {$id}";
        expect(TelegramException::scrub($diagnostic))->not->toContain($credential, $id)
            ->and(ProcessTelegramUpdateJob::describe(new RuntimeException($diagnostic)))->not->toContain($credential, $id);
    }
});

it('keeps support secrets, message text and Telegram ids out of logs and failed_jobs on success and failure paths', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $record) use (&$logged): void {
        $logged[] = $record->message.' '.json_encode($record->context).' '.implode(' ', array_map(fn (mixed $value): string => $value instanceof Throwable ? (string) $value : '', $record->context));
    });

    $updates = new UpdateFactory;
    $token = (string) config('telegram.support.token');
    $secret = (string) config('telegram.support.webhook_secret');
    $previous = (string) config('telegram.support.webhook_secret_previous');

    // Success path through sync queue
    $successUpdate = $updates->fromUser(UpdateFactory::FIRST_USER_ID, 'ru', 'secret_handle')->text('Private user text success');
    $updates->postSupport($successUpdate)->assertOk();
    expect(TelegramUpdate::query()->where('bot_id', 987654321)->where('update_id', $successUpdate['update_id'])->sole()->status)
        ->toBe(TelegramUpdateStatus::Done);

    // Failure path through real database queue into failed_jobs
    config(['queue.default' => 'database']);
    $leakingError = "Boom {$token} {$secret} {$previous} chat ".UpdateFactory::FIRST_USER_ID.' text "Private user text failure"';
    app()->instance(SupportUpdateProcessor::class, new class($leakingError) extends SupportUpdateProcessor
    {
        public function __construct(private readonly string $error) {}

        public function process(#[SensitiveParameter] array $update, TelegramUpdate $row): void
        {
            throw new RuntimeException($this->error);
        }

        public function failed(#[SensitiveParameter] array $update, TelegramUpdate $row, Throwable $e): void {}
    });

    $failUpdate = $updates->text('Private user text failure');
    $updates->postSupport($failUpdate)->assertOk();

    foreach (range(1, 3) as $ignored) {
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'telegram', '--once' => true, '--sleep' => 0])->assertSuccessful();
        $this->travel(15)->seconds();
    }

    $failedRow = TelegramUpdate::query()->where('bot_id', 987654321)->where('update_id', $failUpdate['update_id'])->sole();
    $failedJob = (string) DB::table('failed_jobs')->value('exception');
    $everything = $failedJob."\n".($failedRow->error ?? '')."\n".implode("\n", $logged);

    expect($failedRow->status)->toBe(TelegramUpdateStatus::Failed)
        ->and(DB::table('failed_jobs')->count())->toBe(1);

    foreach ([
        $token,
        'TEST-homi-support-token',
        $secret,
        $previous,
        (string) UpdateFactory::FIRST_USER_ID,
        'Private user text success',
        'Private user text failure',
        'secret_handle',
        'Synthetic',
    ] as $leak) {
        expect($everything)->not->toContain($leak);
    }
});
