<?php

use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\TelegramUpdate;
use App\Providers\AppServiceProvider;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Support\SupportUpdateProcessor;
use App\Telegram\Updates\Contracts\ContactInterceptor;
use App\Telegram\Updates\UpdateProcessor;
use App\Telegram\Updates\UpdateProcessorResolver;
use Illuminate\Support\Facades\Queue;
use Tests\Support\EnvOverride;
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

it('registers support on the hook host and refuses it before the ledger with any credential missing', function (string $key, ?string $value): void {
    config(['telegram.support.'.$key => $value]);
    expect(parse_url(route('hooks.telegram.support'), PHP_URL_HOST))->toBe(UpdateFactory::HOST);
    $this->updates->postSupport($this->updates->text())->assertForbidden();
    $this->updates->postSupport($this->updates->text(), secret: null)->assertForbidden();
    $this->updates->postSupport($this->updates->text(), host: 'api.homi.test')->assertNotFound();
    $this->assertDatabaseCount('telegram_updates', 0);
    Queue::assertNothingPushed();
})->with([
    'blank token' => ['token', ''],
    'null token' => ['token', null],
    'spaces token' => ['token', '   '],
    'blank secret' => ['webhook_secret', ''],
    'blank url' => ['webhook_url', ''],
]);

it('keeps the route default bot fixed regardless of query parameters', function (): void {
    $update = $this->updates->text();
    $this->postJson('https://'.UpdateFactory::HOST.'/telegram/webhook?bot=support', $update, ['X-Telegram-Bot-Api-Secret-Token' => UpdateFactory::SECRET])->assertOk();
    $this->postJson('https://'.UpdateFactory::HOST.'/telegram/support/webhook?bot=main', $update, ['X-Telegram-Bot-Api-Secret-Token' => SUPPORT_TEST_SECRET])->assertOk();

    expect(TelegramUpdate::query()->orderBy('bot_id')->pluck('bot_id')->all())->toBe([123456789, SUPPORT_BOT_ID]);
});

it('isolates both current and previous secrets including expiry and separate rotation windows', function (): void {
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

    // Main's active rotation window never opens support's previous secret, and the reverse.
    config([
        'telegram.webhook.secret_rotated_at' => now()->subSeconds(10)->toIso8601String(),
        'telegram.support.secret_rotated_at' => '',
    ]);
    $this->updates->postSupport($update, $oldSupport)->assertForbidden();
    $this->updates->post($update, $oldMain)->assertOk();

    config([
        'telegram.webhook.secret_rotated_at' => '',
        'telegram.support.secret_rotated_at' => now()->subSeconds(10)->toIso8601String(),
    ]);
    $this->updates->post($update, $oldMain)->assertForbidden();
    $this->updates->postSupport($update, $oldSupport)->assertOk();
});

it('refuses support previous secret when rotation time is missing, relative or in the future, and keeps current working with a malformed previous secret', function (?string $rotatedAt): void {
    $oldSupport = str_repeat('s', 32);
    config([
        'telegram.support.webhook_secret_previous' => $oldSupport,
        'telegram.support.secret_rotated_at' => $rotatedAt,
    ]);
    $this->updates->postSupport($this->updates->text(), $oldSupport)->assertForbidden();
    $this->updates->postSupport($this->updates->text())->assertOk();
})->with([
    'missing' => [null],
    'blank' => [''],
    'relative' => ['now'],
    'future' => ['2099-01-01T00:00:00Z'],
    'unreadable' => ['yesterday'],
]);

it('refuses a malformed support previous secret while keeping the current secret accepted', function (): void {
    config([
        'telegram.support.webhook_secret_previous' => 'short-bad-secret',
        'telegram.support.secret_rotated_at' => now()->subSeconds(10)->toIso8601String(),
    ]);
    $this->updates->postSupport($this->updates->text(), 'short-bad-secret')->assertForbidden();
    $this->updates->postSupport($this->updates->text())->assertOk();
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

it('shares the body cap, separates the throttle buckets, and still throttles an inactive support route separately', function (): void {
    config(['telegram.webhook.rate_limit' => 1, 'telegram.webhook.max_body_bytes' => 128]);
    $this->updates->postSupport(str_repeat('a', 129))->assertStatus(413);
    $this->updates->postSupport('{}')->assertStatus(429);
    $this->updates->post('{}')->assertBadRequest();
    $this->assertDatabaseCount('telegram_updates', 0);

    config(['telegram.support.token' => '']);
    $this->updates->postSupport($this->updates->text())->assertForbidden();
    $this->updates->postSupport($this->updates->text())->assertStatus(429);
});

it('accepts only messages and membership changes, and skips the contact interceptor for support while keeping it on main', function (): void {
    $interceptor = $this->mock(ContactInterceptor::class);
    $interceptor->shouldReceive('intercept')->once()->withArgs(fn (int $sender): bool => $sender === UpdateFactory::FIRST_USER_ID)->andReturn(null);
    $edited = $this->updates->editedMessage();

    $this->updates->postSupport($edited)->assertOk();
    $this->updates->postSupport($this->updates->callback())->assertOk();
    $this->updates->postSupport($this->updates->inlineQuery())->assertOk();
    $this->updates->postSupport($this->updates->chatMember())->assertOk();
    $this->updates->postSupport($this->updates->contact())->assertOk();
    $this->updates->postSupport($this->updates->myChatMember('kicked'))->assertOk();
    $this->updates->post($this->updates->contact())->assertOk();

    expect(TelegramUpdate::query()->where('bot_id', SUPPORT_BOT_ID)->orderBy('id')->pluck('update_type')->all())->toBe(['message', 'my_chat_member'])
        ->and(app(BotMetrics::class)->read('support_updates_processed_total'))->toBe([
            'result=ignored,type=callback_query' => 1,
            'result=ignored,type=chat_member' => 1,
            'result=ignored,type=edited_message' => 1,
            'result=ignored,type=inline_query' => 1,
        ]);
});

it('encrypts only allow-listed support message fields with no text, caption, name or file metadata', function (): void {
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, 'uz', 'secret_username');
    $photo = $factory->photo('Sensitive caption');
    $photo['message']['photo'] = [['file_id' => 'sensitive-file-id', 'file_unique_id' => 'u1', 'width' => 50, 'height' => 50]];
    $photo['message']['reply_to_message'] = ['message_id' => 17, 'text' => 'Sensitive reply', 'from' => ['id' => 55, 'first_name' => 'OtherName']];
    $this->updates->postSupport($photo)->assertOk();

    $plain = $factory->text('Private free text message');
    $this->updates->postSupport($plain)->assertOk();

    $document = $factory->content([
        'document' => ['file_id' => 'doc-file-id', 'file_name' => 'passport.pdf', 'mime_type' => 'application/pdf'],
        'caption' => 'Document caption',
    ]);
    $this->updates->postSupport($document)->assertOk();

    $spoofedKind = $factory->content(['kind' => 'text', 'sticker' => ['file_id' => 'stk-1', 'emoji' => '😀']]);
    $this->updates->postSupport($spoofedKind)->assertOk();

    $startListing = $factory->command('/start', 'l_51358');
    $this->updates->postSupport($startListing)->assertOk();

    $extraText = $factory->command('/start', 'private unstructured text');
    $this->updates->postSupport($extraText)->assertOk();

    $operatorCmd = $factory->command('/close', 'private operator note');
    $this->updates->postSupport($operatorCmd)->assertOk();

    $unknownCmd = $factory->command('/secretcmd', 'secret arg');
    $this->updates->postSupport($unknownCmd)->assertOk();

    $member = $factory->myChatMember('kicked');
    $this->updates->postSupport($member)->assertOk();

    $rows = TelegramUpdate::query()->orderBy('id')->get();
    $allJson = json_encode($rows->map->payload->all(), JSON_THROW_ON_ERROR);

    expect($rows[0]->from_user_id)->toBeNull()
        ->and($rows[0]->payload)->toBe([
            'update_id' => $photo['update_id'],
            'message' => ['chat' => ['id' => UpdateFactory::FIRST_USER_ID], 'message_id' => 1, 'reply_to_message' => ['message_id' => 17], 'kind' => 'photo'],
        ])->and($rows[1]->payload)->toBe([
            'update_id' => $plain['update_id'],
            'message' => ['chat' => ['id' => UpdateFactory::FIRST_USER_ID], 'message_id' => 2, 'kind' => 'text'],
        ])->and($rows[2]->payload)->toBe([
            'update_id' => $document['update_id'],
            'message' => ['chat' => ['id' => UpdateFactory::FIRST_USER_ID], 'message_id' => 3, 'kind' => 'document'],
        ])->and($rows[3]->payload['message']['kind'])->toBe('sticker')
        ->and($rows[4]->payload['message'])->toMatchArray(['command' => 'start', 'argument' => 'l_51358'])
        ->and($rows[5]->payload['message'])->toMatchArray(['command' => 'start'])
        ->and($rows[5]->payload['message'])->not->toHaveKey('argument')
        ->and($rows[6]->payload['message'])->toMatchArray(['command' => 'close'])
        ->and($rows[6]->payload['message'])->not->toHaveKey('argument')
        ->and($rows[7]->payload['message'])->not->toHaveKey('command')
        ->and($rows[7]->payload['message'])->not->toHaveKey('argument')
        ->and($rows[8]->payload)->toBe([
            'update_id' => $member['update_id'],
            'my_chat_member' => ['chat' => ['id' => UpdateFactory::FIRST_USER_ID]],
        ]);

    foreach (['Synthetic', 'Tester', 'secret_username', 'Sensitive', 'OtherName', 'Private free text', 'passport.pdf', 'doc-file-id', 'Document caption', 'unstructured', 'operator note', 'secretcmd', 'secret arg', 'stk-1'] as $forbidden) {
        expect($allJson)->not->toContain($forbidden);
    }

    // After processing, command and argument are stripped while kind remains.
    foreach ($rows->take(5) as $row) {
        app()->call([new ProcessTelegramUpdateJob(SUPPORT_BOT_ID, $row->update_id), 'handle']);
    }

    expect($rows[4]->fresh()->payload)->toBe([
        'update_id' => $startListing['update_id'],
        'message' => ['chat' => ['id' => UpdateFactory::FIRST_USER_ID], 'message_id' => 5, 'kind' => 'text'],
    ]);
});

it('resolves the processor for each bot id and returns null for unknown ids', function (): void {
    $resolver = app(UpdateProcessorResolver::class);

    expect($resolver->for(123456789))->toBeInstanceOf(UpdateProcessor::class)
        ->and($resolver->for(123456789))->not->toBeInstanceOf(SupportUpdateProcessor::class)
        ->and($resolver->for(SUPPORT_BOT_ID))->toBeInstanceOf(SupportUpdateProcessor::class)
        ->and($resolver->for(111222333))->toBeNull()
        ->and($resolver->for(0))->toBeNull();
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

it('fails and redacts an unknown bot row through either job entry point without calling any processor or polluting metrics', function (string $entry): void {
    $main = new RecordingUpdateProcessor;
    app()->instance(UpdateProcessor::class, $main);
    $this->mock(SupportUpdateProcessor::class)->shouldNotReceive('process')->shouldNotReceive('failed');

    $row = TelegramUpdate::factory()->create(['bot_id' => 111222333]);
    $job = new ProcessTelegramUpdateJob($row->bot_id, $row->update_id);
    if ($entry === 'handle') {
        app()->call([$job, 'handle']);
    } else {
        $job->failed(null);
    }

    $metrics = app(BotMetrics::class);
    expect($row->fresh()->status)->toBe(TelegramUpdateStatus::Failed)
        ->and($row->fresh()->error)->toBe('unknown_bot')
        ->and($row->fresh()->payload)->toBe(['update_id' => $row->update_id])
        ->and($main->updateIds())->toBe([])
        ->and($main->failedCalls)->toBe([])
        ->and($metrics->read('telegram_updates_processed_total'))->toBe([])
        ->and($metrics->read('support_updates_processed_total'))->toBe([]);
})->with(['handle', 'failed']);

it('rejects invalid active support configuration at boot without leaking any secret', function (array $overrides, string $error): void {
    $mainPrev = 'main-previous-secret-0123456789-ABCDEFGHIJ';
    $supportPrev = 'support-previous-secret-0123456789-ABCDEF';
    config([
        'telegram.webhook.secret_previous' => $mainPrev,
        'telegram.support.webhook_secret_previous' => $supportPrev,
    ]);
    config($overrides);

    try {
        app()->getProvider(AppServiceProvider::class)->boot();
        test()->fail('Expected boot validation to fail.');
    } catch (LogicException $e) {
        expect($e->getMessage())->toContain($error);

        foreach ([
            (string) config('telegram.bot.token'),
            (string) config('telegram.webhook.secret'),
            $mainPrev,
            (string) config('telegram.support.token'),
            (string) config('telegram.support.webhook_secret'),
            (string) config('telegram.support.webhook_secret_previous'),
            'hunter2',
        ] as $secret) {
            if ($secret !== '' && strlen($secret) >= 6) {
                expect($e->getMessage())->not->toContain($secret);
            }
        }
    }
})->with([
    'host' => [['telegram.support.webhook_url' => 'https://elsewhere.test/telegram/support/webhook'], 'TELEGRAM_SUPPORT_WEBHOOK_URL'],
    'path' => [['telegram.support.webhook_url' => 'https://hook.homi.test/telegram/webhook'], 'TELEGRAM_SUPPORT_WEBHOOK_URL'],
    'http scheme' => [['telegram.support.webhook_url' => 'http://hook.homi.test/telegram/support/webhook'], 'TELEGRAM_SUPPORT_WEBHOOK_URL'],
    'query string' => [['telegram.support.webhook_url' => 'https://hook.homi.test/telegram/support/webhook?x=1'], 'TELEGRAM_SUPPORT_WEBHOOK_URL'],
    'userinfo' => [['telegram.support.webhook_url' => 'https://user:hunter2@hook.homi.test/telegram/support/webhook'], 'TELEGRAM_SUPPORT_WEBHOOK_URL'],
    'port mismatch' => [['telegram.support.webhook_url' => 'https://hook.homi.test:8443/telegram/support/webhook'], 'TELEGRAM_SUPPORT_WEBHOOK_URL'],
    'short secret' => [['telegram.support.webhook_secret' => str_repeat('s', 31)], 'TELEGRAM_SUPPORT_WEBHOOK_SECRET'],
    'long secret' => [['telegram.support.webhook_secret' => str_repeat('s', 257)], 'TELEGRAM_SUPPORT_WEBHOOK_SECRET'],
    'disallowed chars in secret' => [['telegram.support.webhook_secret' => 'invalid secret with spaces and ! 0123456789'], 'TELEGRAM_SUPPORT_WEBHOOK_SECRET'],
    'same secret' => [['telegram.support.webhook_secret' => UpdateFactory::SECRET], 'different webhook secrets'],
    'support previous secret equals main current' => [['telegram.support.webhook_secret_previous' => UpdateFactory::SECRET], 'different webhook secrets'],
    'main previous secret equals support current' => [['telegram.webhook.secret_previous' => SUPPORT_TEST_SECRET], 'different webhook secrets'],
    'same id' => [['telegram.support.token' => '123456789:different-synthetic-token'], 'different bot ids'],
    'malformed token' => [['telegram.support.token' => 'synthetic-token-without-id'], 'TELEGRAM_SUPPORT_BOT_TOKEN'],
    'operators' => [['telegram.support.operator_ids' => range(1, 11)], 'TELEGRAM_SUPPORT_OPERATOR_IDS'],
]);

it('accepts valid active support configuration at boot including 10 operators', function (): void {
    config(['telegram.support.operator_ids' => range(1, 10)]);
    app()->getProvider(AppServiceProvider::class)->boot();
    expect(true)->toBeTrue();
});

it('parses TELEGRAM_SUPPORT_OPERATOR_IDS as unique positive integers and reads the support env keys', function (?string $raw, array $expected): void {
    $config = EnvOverride::with('TELEGRAM_SUPPORT_OPERATOR_IDS', $raw, fn (): array => require config_path('telegram.php'));

    expect($config['support']['operator_ids'])->toBe($expected);
})->with([
    'unset' => [null, []],
    'blank' => ['', []],
    'boolean true' => ['true', []],
    'positive ints with spaces and duplicates' => [' 101, 202 , 101, 303 ', [101, 202, 303]],
    'drops invalid, zero, negative, plus-prefixed and leading zero' => ['0, -5, +42, 0123, abc, 1e3, 777', [777]],
]);

it('skips validation for inactive support', function (): void {
    config(['telegram.support.token' => '', 'telegram.support.webhook_secret' => 'short', 'telegram.support.operator_ids' => range(1, 11)]);
    app()->getProvider(AppServiceProvider::class)->boot();
    $this->updates->postSupport($this->updates->text())->assertForbidden();
});
