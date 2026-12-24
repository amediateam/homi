<?php

use App\Enums\Telegram\TelegramBotKey;
use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\TelegramUpdate;
use App\Services\Delivery\DeliveryPause;
use App\Services\Delivery\TelegramPacer;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\Exceptions\ServerError;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramClient;
use App\Telegram\Client\TelegramException;
use App\Telegram\Support\SupportUpdateProcessor;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/** Synthetic previous support secret with no run of 7 digits (X11). */
const SUPPORT_PREVIOUS_SECRET = 'support-webhook-previous-secret-GHIJKL';

beforeEach(function (): void {
    config([
        'telegram.support.token' => UpdateFactory::SUPPORT_TOKEN,
        'telegram.support.webhook_secret' => UpdateFactory::SUPPORT_SECRET,
        'telegram.support.webhook_secret_previous' => SUPPORT_PREVIOUS_SECRET,
        'telegram.support.webhook_url' => UpdateFactory::SUPPORT_URL,
        'telegram.support.username' => 'homi_support_test',
    ]);
    $this->api = FakeBotApi::install();
});

it('keeps the client and bot selector across copies and reads the token at call time', function (): void {
    $bot = TelegramBot::fromConfig(TelegramBotKey::Support);
    $client = $bot->client()->withoutRetries();
    $serializedBot = serialize($bot);
    $serializedClient = serialize($client);
    config(['telegram.support.token' => '876543219:new-synthetic-support-token']);

    expect($serializedBot.$serializedClient)->not->toContain('TEST-homi-support-token')
        ->and($serializedBot)->toContain('"support"')
        ->and($serializedClient)->toContain('"support"')
        ->and((clone $bot)->getMe()['id'])->toBe(876543219)
        ->and(unserialize($serializedBot)->getMe()['id'])->toBe(876543219)
        ->and((clone $client)->call('getMe')['id'])->toBe(876543219)
        ->and(unserialize($serializedClient)->call('getMe')['id'])->toBe(876543219)
        ->and(app(TelegramBot::class)->getMe()['id'])->toBe(123456789)
        ->and($this->api->bots())->toBe([
            TelegramBotKey::Support,
            TelegramBotKey::Support,
            TelegramBotKey::Support,
            TelegramBotKey::Support,
            TelegramBotKey::Main,
        ]);
});

it('refuses support client calls unless support is fully configured', function (string $key): void {
    expect(TelegramClient::problem(TelegramBotKey::Support))->toBeNull();

    config(['telegram.support.'.$key => '']);
    expect(TelegramClient::problem(TelegramBotKey::Support))->not->toBeNull();

    try {
        TelegramBot::fromConfig(TelegramBotKey::Support)->getMe();
        test()->fail('Expected support client call to refuse when unconfigured.');
    } catch (TelegramException $e) {
        expect($e->configurationMissing)->toBeTrue();
    }

    $this->api->assertNothingSent();
})->with(['token', 'webhook_url', 'webhook_secret']);

it('copies a message, validates its message_id, classifies chat not found for support only and counts the selected bot sends', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $record) use (&$logged): void {
        $logged[] = $record->message.' '.json_encode($record->context);
    });

    $bot = TelegramBot::fromConfig(TelegramBotKey::Support);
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
            ->and($failure->getMessage())->not->toContain('chat not found')
            ->and($failure->getMessage())->not->toContain('private text')
            ->and($failure->getMessage())->not->toContain('20000002');
    }

    $this->api->answer('sendMessage', FakeBotApi::error(400, 'Bad Request: chat not found: operator never started'));
    try {
        $bot->sendMessage(['chat_id' => 20_000_004, 'text' => 'Header']);
        test()->fail('Expected an unreachable destination.');
    } catch (ChatUnreachable $failure) {
        expect($failure->getMessage())->toContain('destination is unreachable')
            ->and($failure->getMessage())->not->toContain('chat not found')
            ->and($failure->getMessage())->not->toContain('operator never started');
    }

    // Main sendMessage and copyMessage keep WP-50 BadRequest classification unchanged (X5).
    $this->api->answer('sendMessage', FakeBotApi::error(400, 'Bad Request: chat not found'));
    expect(fn () => app(TelegramBot::class)->sendMessage(['chat_id' => 10_000_001, 'text' => 'hi']))->toThrow(BadRequest::class);

    $this->api->answer('copyMessage', FakeBotApi::error(400, 'Bad Request: chat not found'));
    expect(fn () => app(TelegramBot::class)->copyMessage(10_000_002, 10_000_001, 42))->toThrow(BadRequest::class)
        ->and(implode("\n", $logged))->not->toContain('chat not found');

    $metrics = app(BotMetrics::class);
    expect($metrics->read('support_send_total'))->toEqual([
        'method=copyMessage,result=400' => 1,
        'method=copyMessage,result=ok' => 5,
        'method=sendMessage,result=400' => 1,
    ])->and($metrics->read('telegram_send_total'))->toEqual([
        'method=copyMessage,result=400' => 1,
        'method=sendMessage,result=400' => 1,
    ]);
});

it('does not pace support calls in the transport and does not retry a support copy after an ambiguous upstream failure', function (): void {
    $this->freezeTime();
    config(['telegram.pacing.global_per_second' => 1]);
    $bot = TelegramBot::fromConfig(TelegramBotKey::Support);

    expect($bot->copyMessage(20_000_001, 10_000_001, 42))->toBe(1001)
        ->and($bot->copyMessage(20_000_001, 10_000_001, 43))->toBe(1002);

    $this->api->answer('copyMessage', FakeBotApi::serverError());
    expect(fn () => $bot->copyMessage(20_000_001, 10_000_001, 44))->toThrow(ServerError::class)
        ->and($this->api->methods())->toBe(['copyMessage', 'copyMessage', 'copyMessage']);
});

it('paces support reservations under its own bot id, ignores delivery pause and logs breaker opening with bot key', function (): void {
    $this->freezeTime();
    Log::spy();
    config(['telegram.pacing.global_per_second' => 1, 'telegram.pacing.breaker_threshold' => 2]);

    $mainPacer = app(TelegramPacer::class);
    $supportPacer = $mainPacer->forBot(TelegramBotKey::Support);

    expect($mainPacer->reserve(20_000_001)->allowed)->toBeTrue();
    app(DeliveryPause::class)->on();
    expect($mainPacer->blocked()?->cause)->toBe('paused')
        ->and($supportPacer->blocked())->toBeNull()
        ->and($supportPacer->reserve(20_000_001)->allowed)->toBeTrue()
        ->and($supportPacer->reserve(20_000_002)->cause)->toBe('global');

    $this->travel(1)->second();
    config(['telegram.pacing.global_per_second' => 25]);
    expect($supportPacer->reserve(20_000_001)->allowed)->toBeTrue()
        ->and($supportPacer->reserve(20_000_001)->cause)->toBe('chat')
        ->and($supportPacer->reserve(20_000_002)->allowed)->toBeTrue();

    $supportPacer->recordFailure();
    $supportPacer->recordFailure();
    expect($supportPacer->blocked()?->cause)->toBe('breaker')
        ->and(app(BotMetrics::class)->read('support_send_deferred_total'))->toBe(['cause=chat' => 1, 'cause=global' => 1])
        ->and(app(BotMetrics::class)->read('telegram_send_deferred_total'))->toBe([])
        ->and(app(BotMetrics::class)->read('support_breaker_open_total'))->toBe(['_' => 1])
        ->and(app(BotMetrics::class)->read('telegram_breaker_open_total'))->toBe([]);

    Log::shouldHaveReceived('warning')->once()->with('telegram.breaker.open', [
        'reason' => 'failure_threshold',
        'count' => 2,
        'bot' => TelegramBotKey::Support->value,
    ]);
});

it('refuses telegram:webhook when either main or support URL is on a protected or non-ASCII host regardless of --bot', function (string $action, string $bot, array $overrides, string $expectedError): void {
    config($overrides);

    expect(Artisan::call('telegram:webhook', ['action' => $action, '--bot' => $bot]))->toBe(1)
        ->and(Artisan::output())->toContain($expectedError);
    $this->api->assertNothingSent();
})->with([
    'info --bot=support with protected main URL and blank support URL' => [
        'info',
        'support',
        ['telegram.webhook.url' => 'https://hook.homi.uz/telegram/webhook', 'telegram.support.webhook_url' => ''],
        'server host',
    ],
    'delete --bot=support with protected main URL and blank support URL' => [
        'delete',
        'support',
        ['telegram.webhook.url' => 'https://hook.staging.homi.uz/telegram/webhook', 'telegram.support.webhook_url' => ''],
        'server host',
    ],
    'info --bot=support with protected main URL and configured dev support URL' => [
        'info',
        'support',
        ['telegram.webhook.url' => 'https://hook.homi.uz/telegram/webhook'],
        'server host',
    ],
    'delete --bot=support with protected main URL and configured dev support URL' => [
        'delete',
        'support',
        ['telegram.webhook.url' => 'https://hook.homi.uz/telegram/webhook'],
        'server host',
    ],
    'info --bot=main with protected support URL' => [
        'info',
        'main',
        ['telegram.support.webhook_url' => 'https://hook.homi.uz/telegram/support/webhook'],
        'server host',
    ],
    'delete --bot=main with protected support URL' => [
        'delete',
        'main',
        ['telegram.support.webhook_url' => 'https://hook.staging.homi.uz/telegram/support/webhook'],
        'server host',
    ],
    'info --bot=support with non-ASCII main URL' => [
        'info',
        'support',
        ['telegram.webhook.url' => 'https://hook%2Ehomi%2Euz/telegram/webhook'],
        'plain https host',
    ],
    'info --bot=main with non-ASCII support URL' => [
        'info',
        'main',
        ['telegram.support.webhook_url' => 'https://hook%2Ehomi%2Euz/telegram/support/webhook'],
        'plain https host',
    ],
]);

it('refuses telegram:webhook --bot=support unless support is fully configured', function (string $action, string $missingKey): void {
    config(['telegram.support.'.$missingKey => '']);

    expect(Artisan::call('telegram:webhook', ['action' => $action, '--bot' => 'support']))->toBe(1)
        ->and(Artisan::output())->toContain('The support bot is not configured');
    $this->api->assertNothingSent();
})->with(['set', 'info', 'delete'])->with(['token', 'webhook_url', 'webhook_secret']);

it('refuses a serialized client or bot whose bot key is present but unknown, and reads a payload without one as main', function (): void {
    $client = serialize(TelegramBot::fromConfig(TelegramBotKey::Support)->client()->withoutRetries());
    $bot = serialize(TelegramBot::fromConfig(TelegramBotKey::Support));

    expect(fn (): mixed => unserialize(str_replace('s:7:"support"', 's:7:"suppory"', $client)))->toThrow(UnexpectedValueException::class)
        ->and(fn (): mixed => unserialize(str_replace('s:7:"support"', 's:7:"suppory"', $bot)))->toThrow(UnexpectedValueException::class)
        ->and(TelegramBotKey::fromSerialized([]))->toBe(TelegramBotKey::Main)
        ->and(TelegramBotKey::fromSerialized(['bot' => 'support']))->toBe(TelegramBotKey::Support)
        ->and(fn (): TelegramBotKey => TelegramBotKey::fromSerialized(['bot' => null]))->toThrow(UnexpectedValueException::class);
});

it('sets, inspects and deletes the support webhook with its own settings and checks per-bot ledger health and metrics', function (): void {
    $this->artisan('telegram:webhook', ['action' => 'set', '--bot' => 'support'])->assertSuccessful();
    expect($this->api->calls()[0][1])->toMatchArray([
        'url' => UpdateFactory::SUPPORT_URL,
        'secret_token' => UpdateFactory::SUPPORT_SECRET,
        'allowed_updates' => ['message', 'my_chat_member'],
    ]);

    $this->api->answer('getWebhookInfo', FakeBotApi::ok([
        'url' => UpdateFactory::SUPPORT_URL,
        'pending_update_count' => 2,
        'last_error_date' => 1_790_000_000,
        'last_error_message' => 'Sensitive Telegram error with '.UpdateFactory::SUPPORT_SECRET,
        'max_connections' => 40,
        'allowed_updates' => ['message', 'my_chat_member'],
    ]));
    expect(Artisan::call('telegram:webhook', ['action' => 'info', '--bot' => 'support']))->toBe(0);
    $infoOutput = Artisan::output();
    expect($infoOutput)->toContain('Reported by Telegram')
        ->and($infoOutput)->not->toContain('Sensitive Telegram error')
        ->and($infoOutput)->not->toContain(UpdateFactory::SUPPORT_SECRET)
        ->and($infoOutput)->not->toContain(UpdateFactory::SUPPORT_TOKEN);

    $this->artisan('telegram:webhook', ['action' => 'delete', '--bot' => 'support'])->assertSuccessful();

    // Support webhook command still refuses wrong path and production.
    config(['telegram.support.webhook_url' => 'https://hook.homi.test/telegram/webhook']);
    $this->artisan('telegram:webhook', ['action' => 'set', '--bot' => 'support'])->assertFailed();
    config(['telegram.support.webhook_url' => UpdateFactory::SUPPORT_URL]);
    app()['env'] = 'production';
    $this->artisan('telegram:webhook', ['action' => 'set', '--bot' => 'support'])->assertFailed();
    app()['env'] = 'testing';

    TelegramUpdate::factory()->create(['bot_id' => UpdateFactory::SUPPORT_BOT_ID, 'created_at' => now()->subMinutes(16)]);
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
        ->and($this->api->bots())->toBe([
            TelegramBotKey::Support,
            TelegramBotKey::Support,
            TelegramBotKey::Support,
            TelegramBotKey::Main,
            TelegramBotKey::Main,
            TelegramBotKey::Support,
            TelegramBotKey::Support,
        ]);
    $this->artisan('telegram:close-abandoned')
        ->expectsOutput('main: 2')
        ->expectsOutput('support: 1')
        ->expectsOutput('unknown: 1')
        ->assertSuccessful();
    expect($unknown->fresh()->payload)->toBe(['update_id' => $unknown->update_id])
        ->and($metrics->read('telegram_updates_processed_total'))->toBe(['result=failed,type=message' => 2])
        ->and($metrics->read('support_updates_processed_total'))->toBe(['result=failed,type=message' => 1]);
});

it('schedules support health only when active, accepts an unpublished username, skips incomplete config and rejects bad selectors', function (): void {
    config(['telegram.support.username' => null]);
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, 'telegram:health') && str_contains((string) $event->command, '--bot'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('*/5 * * * *')
        ->and($event->environments)->toBe(['staging', 'production'])
        ->and($event->filtersPass(app()))->toBeTrue();
    $this->artisan('telegram:health', ['--bot' => 'support'])->assertSuccessful();

    config(['telegram.support.webhook_url' => '']);
    expect($event->filtersPass(app()))->toBeFalse();
    $this->api = FakeBotApi::install();
    $this->artisan('telegram:health', ['--bot' => 'support'])->assertSuccessful();
    $this->artisan('telegram:health', ['--bot' => 'unknown'])->assertFailed();
    $this->artisan('telegram:webhook', ['action' => 'info', '--bot' => 'unknown'])->assertFailed();
    expect($this->api->calls())->toBe([]);
});

it('hides support requests, cache keys, fields and credentials in Telescope and scrubs every diagnostic needle', function (): void {
    config(['telescope.record_all' => true]);
    $token = UpdateFactory::SUPPORT_TOKEN;
    $secret = UpdateFactory::SUPPORT_SECRET;
    $previous = SUPPORT_PREVIOUS_SECRET;
    $id = (string) UpdateFactory::FIRST_USER_ID;
    $kept = fn (IncomingEntry $entry): bool => collect(Telescope::$filterUsing)->every(fn (callable $filter): bool => $filter($entry));

    // Positive controls: benign main entries stay recorded.
    expect($kept(IncomingEntry::make(['message' => 'main bot sync completed', 'context' => ['bot' => 'main']])->type(EntryType::LOG)))->toBeTrue()
        ->and($kept(IncomingEntry::make(['sql' => 'select * from "radars" where "user_id" = 5'])->type(EntryType::QUERY)))->toBeTrue()
        ->and($kept(IncomingEntry::make(['type' => 'hit', 'key' => 'bot:asset:123456789:welcome', 'value' => 'file-id'])->type(EntryType::CACHE)))->toBeTrue()
        ->and($kept(IncomingEntry::make(['class' => 'RuntimeException', 'message' => 'Unrelated main failure'])->type(EntryType::EXCEPTION)))->toBeTrue();

    foreach ([200, 500] as $status) {
        expect($kept(IncomingEntry::make([
            'uri' => '/telegram/support/webhook', 'response_status' => $status,
            'headers' => ['x-telegram-bot-api-secret-token' => [$secret]],
            'payload' => ['message' => ['chat' => ['id' => $id], 'text' => 'Sensitive text']],
        ])->type(EntryType::REQUEST)))->toBeFalse();
    }

    // LOG entries are dropped solely by containsSupportData() (pre-WP-59 filters ignore EntryType::LOG).
    foreach (['telegram_chat_id', 'operator_chat_id'] as $column) {
        expect($kept(IncomingEntry::make(['sql' => "select {$column} where id = {$id}"])->type(EntryType::QUERY)))->toBeFalse()
            ->and($kept(IncomingEntry::make(['message' => "SQL error on {$column} = {$id}"])->type(EntryType::EXCEPTION)))->toBeFalse()
            ->and($kept(IncomingEntry::make(['message' => "failed for {$column}={$id}"])->type(EntryType::LOG)))->toBeFalse()
            ->and($kept(IncomingEntry::make(['context' => [$column => $id]])->type(EntryType::LOG)))->toBeFalse();
    }

    foreach (["support:gap:header:7:{$id}", 'support:gap:receipt:7', 'support:gap:blocked:7', 'support:gap:too_many:7'] as $key) {
        expect($kept(IncomingEntry::make(['key' => $key])->type(EntryType::CACHE)))->toBeFalse()
            ->and($kept(IncomingEntry::make(['command' => 'get homi-cache-'.$key])->type(EntryType::REDIS)))->toBeFalse();
    }

    // X3: support: cache and Redis entries are dropped solely by SENSITIVE_KEYS.
    expect($kept(IncomingEntry::make(['uri' => 'https://api.telegram.org/bot'.$token.'/copyMessage'])->type(EntryType::CLIENT_REQUEST)))->toBeFalse()
        ->and($kept(IncomingEntry::make(['key' => 'tg:pace:user:'.UpdateFactory::SUPPORT_BOT_ID.':'.$id])->type(EntryType::CACHE)))->toBeFalse()
        ->and($kept(IncomingEntry::make(['command' => 'get homi-cache-tg:pace:user:'.UpdateFactory::SUPPORT_BOT_ID.':'.$id])->type(EntryType::REDIS)))->toBeFalse()
        ->and($kept(IncomingEntry::make(['type' => 'hit', 'key' => 'support:limit:'.$id, 'value' => 1])->type(EntryType::CACHE)))->toBeFalse()
        ->and($kept(IncomingEntry::make(['connection' => 'cache', 'command' => 'get homi-cache-support:limit:'.$id])->type(EntryType::REDIS)))->toBeFalse();

    // X11: each needle is asserted separately and support secrets have no 7-digit run.
    foreach ([$token, rawurlencode($token), rawurlencode(rawurlencode($token)), $secret, rawurlencode($secret), $previous, rawurlencode($previous)] as $credential) {
        expect($kept(IncomingEntry::make(['message' => 'Failed with '.$credential])->type(EntryType::EXCEPTION)))->toBeFalse()
            ->and($kept(IncomingEntry::make(['message' => 'Logged '.$credential])->type(EntryType::LOG)))->toBeFalse();

        $diagnostic = "Credentials {$credential} for {$id}";
        $scrubbed = TelegramException::scrub($diagnostic);
        $described = ProcessTelegramUpdateJob::describe(new RuntimeException($diagnostic));

        expect($scrubbed)->not->toContain($credential)
            ->and($scrubbed)->not->toContain($id)
            ->and($described)->not->toContain($credential)
            ->and($described)->not->toContain($id);
    }
});

it('keeps support secrets, message text and Telegram ids out of logs and failed_jobs on success and failure paths', function (): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $record) use (&$logged): void {
        $logged[] = $record->message.' '.json_encode($record->context).' '.implode(' ', array_map(fn (mixed $value): string => $value instanceof Throwable ? (string) $value : '', $record->context));
    });

    $updates = new UpdateFactory;
    $token = UpdateFactory::SUPPORT_TOKEN;
    $secret = UpdateFactory::SUPPORT_SECRET;
    $previous = SUPPORT_PREVIOUS_SECRET;

    // Success path through sync queue
    $successUpdate = $updates->fromUser(UpdateFactory::FIRST_USER_ID, 'ru', 'secret_handle')->text('Private user text success');
    $updates->postSupport($successUpdate)->assertOk();
    expect(TelegramUpdate::query()->where('bot_id', UpdateFactory::SUPPORT_BOT_ID)->where('update_id', $successUpdate['update_id'])->sole()->status)
        ->toBe(TelegramUpdateStatus::Done);

    // Failure path through real database queue into failed_jobs
    config(['queue.default' => 'database']);
    $leakingError = "Boom {$token} {$secret} {$previous} chat ".UpdateFactory::FIRST_USER_ID.' text "Private user text failure", caption "Private caption failure", name "Private Name Failure", username "private_handle_failure"';
    app()->instance(SupportUpdateProcessor::class, new class($leakingError) extends SupportUpdateProcessor
    {
        public function __construct(private readonly string $error) {}

        public function process(#[SensitiveParameter] array $update, TelegramUpdate $row): void
        {
            throw new RuntimeException($this->error);
        }

        public function failed(#[SensitiveParameter] array $update, TelegramUpdate $row, Throwable $e): void {}
    });

    $failUpdate = $updates->fromUser(username: 'private_handle_failure')->photo('Private caption failure');
    $failUpdate['message']['from']['first_name'] = 'Private Name Failure';
    $updates->postSupport($failUpdate)->assertOk();

    for ($attempt = 0; $attempt < 10; $attempt++) {
        $availableAt = DB::table('jobs')->where('queue', 'telegram-support')->min('available_at');

        if ($availableAt === null) {
            break;
        }

        if ((int) $availableAt > now()->getTimestamp()) {
            $this->travelTo(CarbonImmutable::createFromTimestamp((int) $availableAt));
        }

        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'telegram-support', '--once' => true, '--sleep' => 0])->assertSuccessful();
    }

    expect(DB::table('jobs')->where('queue', 'telegram-support')->count())->toBe(0);

    $failedRow = TelegramUpdate::query()->where('bot_id', UpdateFactory::SUPPORT_BOT_ID)->where('update_id', $failUpdate['update_id'])->sole();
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
        'Private caption failure',
        'Private Name Failure',
        'private_handle_failure',
        'secret_handle',
        'Synthetic',
    ] as $leak) {
        expect($everything)->not->toContain($leak);
    }
});

it('still runs a support update that the release before the split queued on telegram', function (): void {
    // The release before the split pushed the updates of both bots there.
    config(['queue.default' => 'database', 'telegram.support.queue' => 'telegram']);
    $updates = new UpdateFactory;
    $update = $updates->text();
    $updates->postSupport($update)->assertOk();
    expect(DB::table('jobs')->pluck('queue')->all())->toBe(['telegram']);

    config(['telegram.support.queue' => 'telegram-support']);
    $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'telegram', '--once' => true, '--sleep' => 0])->assertSuccessful();

    expect(DB::table('jobs')->where('queue', 'telegram')->count())->toBe(0)
        ->and(TelegramUpdate::query()->where('bot_id', UpdateFactory::SUPPORT_BOT_ID)->where('update_id', $update['update_id'])->sole()->status)->toBe(TelegramUpdateStatus::Done)
        ->and(app(BotMetrics::class)->read('support_updates_processed_total'))->toBe(['result=done,type=message' => 1]);
});
