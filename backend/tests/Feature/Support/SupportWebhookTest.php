<?php

use App\Enums\Telegram\TelegramBotKey;
use App\Enums\TelegramUpdateStatus;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\TelegramUpdate;
use App\Providers\AppServiceProvider;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Client\TelegramBotIdentity;
use App\Telegram\Rendering\BotText;
use App\Telegram\Support\SupportUpdateProcessor;
use App\Telegram\Updates\Contracts\ContactInterceptor;
use App\Telegram\Updates\UpdateProcessor;
use App\Telegram\Updates\UpdateProcessorResolver;
use App\Telegram\Updates\UpdateRedactor;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\EnvOverride;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\RecordingUpdateProcessor;
use Tests\Support\Telegram\UpdateFactory;

beforeEach(function (): void {
    config([
        'telegram.support.token' => UpdateFactory::SUPPORT_TOKEN,
        'telegram.support.webhook_secret' => UpdateFactory::SUPPORT_SECRET,
        'telegram.support.webhook_url' => UpdateFactory::SUPPORT_URL,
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
    $this->postJson('https://'.UpdateFactory::HOST.'/telegram/support/webhook?bot=main', $update, ['X-Telegram-Bot-Api-Secret-Token' => UpdateFactory::SUPPORT_SECRET])->assertOk();

    expect(TelegramUpdate::query()->orderBy('bot_id')->pluck('bot_id')->all())->toBe([123456789, UpdateFactory::SUPPORT_BOT_ID]);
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
    foreach ([UpdateFactory::SUPPORT_SECRET, $oldSupport] as $secret) {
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

it('refuses support previous secret with an invalid rotation time or malformed secret while keeping current accepted', function (string $previous, ?string $rotatedAt): void {
    config([
        'telegram.support.webhook_secret_previous' => $previous,
        'telegram.support.secret_rotated_at' => $rotatedAt === 'recent' ? now()->subSeconds(10)->toIso8601String() : $rotatedAt,
    ]);
    $this->updates->postSupport($this->updates->text(), $previous)->assertForbidden();
    $this->updates->postSupport($this->updates->text())->assertOk();
})->with([
    'missing rotation time' => [str_repeat('s', 32), null],
    'blank rotation time' => [str_repeat('s', 32), ''],
    'relative rotation time' => [str_repeat('s', 32), 'now'],
    'future rotation time' => [str_repeat('s', 32), '2099-01-01T00:00:00Z'],
    'unreadable rotation time' => [str_repeat('s', 32), 'yesterday'],
    'malformed previous secret' => ['short-bad-secret', 'recent'],
]);

it('deduplicates and reports each bot in its own series', function (): void {
    $update = $this->updates->text();
    $this->updates->post($update)->assertExactJson(['ok' => true]);
    $this->updates->postSupport($update)->assertExactJson(['ok' => true]);
    $this->updates->post($update)->assertExactJson(['ok' => true, 'duplicate' => true]);
    $this->updates->postSupport($update)->assertExactJson(['ok' => true, 'duplicate' => true]);

    Queue::assertPushedOn('telegram-support', ProcessTelegramUpdateJob::class, fn (ProcessTelegramUpdateJob $job): bool => $job->botId === UpdateFactory::SUPPORT_BOT_ID);
    expect(TelegramUpdate::query()->orderBy('bot_id')->pluck('bot_id')->all())->toBe([123456789, UpdateFactory::SUPPORT_BOT_ID]);
    $metrics = app(BotMetrics::class);
    expect($metrics->read('webhook_requests_total'))->toBe(['status=200' => 2])
        ->and($metrics->read('support_webhook_requests_total'))->toBe(['status=200' => 2])
        ->and($metrics->read('telegram_updates_processed_total'))->toBe(['result=duplicate,type=message' => 1])
        ->and($metrics->read('support_updates_processed_total'))->toBe(['result=duplicate,type=message' => 1]);
});

it('keys the webhook limiter per bot and IP, shares the body cap, and still throttles an inactive support route separately', function (): void {
    $limiter = RateLimiter::limiter('telegram-webhook');
    expect($limiter)->not->toBeNull();

    $routedRequest = function (string $path, string $ip): Request {
        $request = Request::create('https://'.UpdateFactory::HOST.$path, 'POST', server: ['REMOTE_ADDR' => $ip]);
        $route = app('router')->getRoutes()->match($request);
        $request->setRouteResolver(fn () => $route);

        return $request;
    };

    $mainLimit = $limiter($routedRequest(UpdateFactory::PATH, '10.0.0.5'));
    $supportLimit = $limiter($routedRequest(TelegramBotIdentity::SUPPORT_PATH, '10.0.0.5'));
    expect($mainLimit)->toBeInstanceOf(Limit::class)
        ->and($mainLimit->key)->toBe('123456789|10.0.0.5')
        ->and($supportLimit)->toBeInstanceOf(Limit::class)
        ->and($supportLimit->key)->toBe('support|'.UpdateFactory::SUPPORT_BOT_ID.'|10.0.0.5');

    config(['telegram.webhook.rate_limit' => 1, 'telegram.webhook.max_body_bytes' => 128]);
    $this->updates->postSupport(str_repeat('a', 129))->assertStatus(413);
    $this->updates->postSupport('{}')->assertStatus(429);
    $this->updates->post('{}')->assertBadRequest();
    $this->assertDatabaseCount('telegram_updates', 0);

    config(['telegram.support.token' => '']);
    $inactiveSupportLimit = $limiter($routedRequest(TelegramBotIdentity::SUPPORT_PATH, '10.0.0.5'));
    expect($inactiveSupportLimit)->toBeInstanceOf(Limit::class)
        ->and($inactiveSupportLimit->key)->toBe('support|0|10.0.0.5');
    $this->updates->postSupport($this->updates->text())->assertForbidden();
    $this->updates->postSupport($this->updates->text())->assertStatus(429);
});

it('accepts only messages and membership changes, and skips the contact interceptor for support even with from.id and contact set', function (): void {
    $interceptor = $this->mock(ContactInterceptor::class);
    $interceptor->shouldReceive('intercept')->once()->withArgs(fn (int $sender): bool => $sender === UpdateFactory::FIRST_USER_ID)->andReturn(null);

    $supportContact = $this->updates->contact();
    expect($supportContact['message']['from']['id'] ?? null)->toBe(UpdateFactory::FIRST_USER_ID)
        ->and($supportContact['message']['chat']['id'] ?? null)->toBe(UpdateFactory::FIRST_USER_ID)
        ->and($supportContact['message']['chat']['type'] ?? null)->toBe('private')
        ->and($supportContact['message']['contact']['phone_number'] ?? null)->toBe(UpdateFactory::PHONE);

    $this->updates->postSupport($this->updates->editedMessage())->assertOk();
    $this->updates->postSupport($this->updates->callback())->assertOk();
    $this->updates->postSupport($this->updates->inlineQuery())->assertOk();
    $this->updates->postSupport($this->updates->chatMember())->assertOk();
    $this->updates->postSupport($supportContact)->assertOk();
    $this->updates->postSupport($this->updates->myChatMember('kicked'))->assertOk();
    $this->updates->post($this->updates->contact())->assertOk();

    $supportRows = TelegramUpdate::query()->where('bot_id', UpdateFactory::SUPPORT_BOT_ID)->orderBy('id')->get();
    expect($supportRows->pluck('update_type')->all())->toBe(['message', 'my_chat_member'])
        ->and($supportRows[0]->from_user_id)->toBeNull()
        ->and($supportRows[0]->payload['message']['kind'])->toBe('contact')
        ->and($supportRows[0]->payload['message'])->not->toHaveKey('contact')
        ->and(json_encode($supportRows[0]->payload, JSON_THROW_ON_ERROR))->not->toContain(UpdateFactory::PHONE)
        ->and(app(BotMetrics::class)->read('support_updates_processed_total'))->toBe([
            'result=ignored,type=callback_query' => 1,
            'result=ignored,type=chat_member' => 1,
            'result=ignored,type=edited_message' => 1,
            'result=ignored,type=inline_query' => 1,
        ]);
});

it('encrypts only allow-listed support message fields with no text, caption, name or file metadata', function (): void {
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, 'uz-UZ', 'secret_username');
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

    $spoofedKindOnly = $factory->content(['kind' => 'text']);
    $this->updates->postSupport($spoofedKindOnly)->assertOk();

    $startListing = $factory->command('/start', 'l_51358');
    $this->updates->postSupport($startListing)->assertOk();

    $extraText = $factory->command('/start', 'private unstructured text');
    $this->updates->postSupport($extraText)->assertOk();

    $unknownCmd = $factory->command('/secretcmd', 'secret arg');
    $this->updates->postSupport($unknownCmd)->assertOk();

    $member = $factory->myChatMember('kicked');
    $this->updates->postSupport($member)->assertOk();

    $rows = TelegramUpdate::query()->orderBy('id')->get();
    $allJson = json_encode($rows->map->payload->all(), JSON_THROW_ON_ERROR);

    expect($rows[0]->from_user_id)->toBeNull()
        ->and($rows[0]->payload)->toBe([
            'update_id' => $photo['update_id'],
            'message' => [
                'chat' => ['id' => UpdateFactory::FIRST_USER_ID, 'type' => 'private'],
                'message_id' => 1,
                'reply_to_message' => ['message_id' => 17],
                'kind' => 'photo',
                'from' => ['language_code' => 'uz'],
            ],
        ])->and($rows[1]->payload)->toBe([
            'update_id' => $plain['update_id'],
            'message' => [
                'chat' => ['id' => UpdateFactory::FIRST_USER_ID, 'type' => 'private'],
                'message_id' => 2,
                'kind' => 'text',
                'from' => ['language_code' => 'uz'],
            ],
        ])->and($rows[2]->payload)->toBe([
            'update_id' => $document['update_id'],
            'message' => [
                'chat' => ['id' => UpdateFactory::FIRST_USER_ID, 'type' => 'private'],
                'message_id' => 3,
                'kind' => 'document',
                'from' => ['language_code' => 'uz'],
            ],
        ])->and($rows[3]->payload['message']['kind'])->toBe('sticker')
        ->and($rows[4]->payload['message']['kind'])->toBe('other')
        ->and($rows[5]->payload['message'])->toMatchArray(['command' => 'start', 'argument' => 'l_51358'])
        ->and($rows[6]->payload['message'])->toMatchArray(['command' => 'start'])
        ->and($rows[6]->payload['message'])->not->toHaveKey('argument')
        ->and($rows[7]->payload['message'])->not->toHaveKey('command')
        ->and($rows[7]->payload['message'])->not->toHaveKey('argument')
        ->and($rows[8]->payload)->toBe([
            'update_id' => $member['update_id'],
            'my_chat_member' => [
                'chat' => ['id' => UpdateFactory::FIRST_USER_ID, 'type' => 'private'],
                'new_chat_member' => ['status' => 'kicked'],
            ],
        ]);

    foreach (['Synthetic', 'Tester', 'secret_username', 'Sensitive', 'OtherName', 'Private free text', 'passport.pdf', 'doc-file-id', 'Document caption', 'unstructured', 'secretcmd', 'secret arg', 'stk-1', 'uz-UZ'] as $forbidden) {
        expect($allJson)->not->toContain($forbidden);
    }

    // After processing, command, argument and from.language_code are stripped while kind and chat.type remain.
    foreach ($rows->take(6) as $row) {
        app()->call([new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, $row->update_id), 'handle']);
        $this->travel(2)->seconds();
    }

    expect($rows[5]->fresh()->payload)->toBe([
        'update_id' => $startListing['update_id'],
        'message' => [
            'chat' => ['id' => UpdateFactory::FIRST_USER_ID, 'type' => 'private'],
            'message_id' => 6,
            'kind' => 'text',
        ],
    ]);
});

it('keeps allow-listed support chat types and drops unknown chat types for messages and membership updates', function (string $chatType, bool $kept): void {
    $redactor = app(UpdateRedactor::class);

    $messageUpdate = $this->updates->text();
    $messageUpdate['message']['chat']['type'] = $chatType;
    $storedMessage = $redactor->beforeSupportStore($messageUpdate, 'message', 'homi_support_test');
    $afterMessage = $redactor->afterSupportProcessing($storedMessage, 'message');

    $memberUpdate = $this->updates->myChatMember('member');
    $memberUpdate['my_chat_member']['chat']['type'] = $chatType;
    $storedMember = $redactor->beforeSupportStore($memberUpdate, 'my_chat_member', 'homi_support_test');
    $afterMember = $redactor->afterSupportProcessing($storedMember, 'my_chat_member');

    if ($kept) {
        expect($storedMessage['message']['chat']['type'] ?? null)->toBe($chatType)
            ->and($afterMessage['message']['chat']['type'] ?? null)->toBe($chatType)
            ->and($storedMember['my_chat_member']['chat']['type'] ?? null)->toBe($chatType)
            ->and($afterMember['my_chat_member']['chat']['type'] ?? null)->toBe($chatType);
    } else {
        expect($storedMessage['message']['chat'])->not->toHaveKey('type')
            ->and($afterMessage['message']['chat'])->not->toHaveKey('type')
            ->and($storedMember['my_chat_member']['chat'])->not->toHaveKey('type')
            ->and($afterMember['my_chat_member']['chat'])->not->toHaveKey('type');
    }
})->with([
    'private' => ['private', true],
    'group' => ['group', true],
    'supergroup' => ['supergroup', true],
    'channel' => ['channel', true],
    'sender (dropped)' => ['sender', false],
    'uppercase PRIVATE (dropped)' => ['PRIVATE', false],
    'blank (dropped)' => ['', false],
]);

it('keeps allow-listed my_chat_member statuses and drops unknown statuses', function (string $status, bool $kept): void {
    $redactor = app(UpdateRedactor::class);
    $memberUpdate = $this->updates->myChatMember($status);

    $stored = $redactor->beforeSupportStore($memberUpdate, 'my_chat_member', 'homi_support_test');
    $after = $redactor->afterSupportProcessing($stored, 'my_chat_member');

    if ($kept) {
        expect($stored['my_chat_member']['new_chat_member'] ?? null)->toBe(['status' => $status])
            ->and($after['my_chat_member']['new_chat_member'] ?? null)->toBe(['status' => $status]);
    } else {
        expect($stored['my_chat_member'])->not->toHaveKey('new_chat_member')
            ->and($after['my_chat_member'])->not->toHaveKey('new_chat_member');
    }
})->with([
    'creator' => ['creator', true],
    'administrator' => ['administrator', true],
    'member' => ['member', true],
    'restricted' => ['restricted', true],
    'left' => ['left', true],
    'kicked' => ['kicked', true],
    'banned (dropped)' => ['banned', false],
    'blank (dropped)' => ['', false],
]);

it('reduces message.from.language_code by WP-40 rules on store and drops it after processing', function (?string $raw, ?string $expected): void {
    $redactor = app(UpdateRedactor::class);
    $update = $this->updates->text();

    if ($raw === null) {
        unset($update['message']['from']['language_code']);
    } else {
        $update['message']['from']['language_code'] = $raw;
    }

    $stored = $redactor->beforeSupportStore($update, 'message', 'homi_support_test');
    $after = $redactor->afterSupportProcessing($stored, 'message');

    if ($expected === null) {
        expect($stored['message'])->not->toHaveKey('from');
    } else {
        expect($stored['message']['from'] ?? null)->toBe(['language_code' => $expected]);

        if ($raw !== null && $raw !== $expected) {
            expect(json_encode($stored, JSON_THROW_ON_ERROR))->not->toContain('"'.$raw.'"');
        }
    }

    expect($after['message'])->not->toHaveKey('from');
})->with([
    'uz' => ['uz', 'uz'],
    'uz-UZ' => ['uz-UZ', 'uz'],
    'uz-Latn' => ['uz-Latn', 'uz'],
    'en' => ['en', 'en'],
    'en-GB' => ['en-GB', 'en'],
    'EN upper' => ['EN', 'en'],
    'ru' => ['ru', 'ru'],
    'ru-RU' => ['ru-RU', 'ru'],
    'de falls back to ru' => ['de', 'ru'],
    'fr-CA falls back to ru' => ['fr-CA', 'ru'],
    'blank omitted' => ['   ', null],
    'missing omitted' => [null, null],
]);

it('strips a support row that failed for good after its processor saw the language and command, and leaves a main row as stored', function (): void {
    $seen = [];
    $support = $this->mock(SupportUpdateProcessor::class);
    $support->shouldReceive('failed')->once()->withArgs(function (array $update, TelegramUpdate $row, Throwable $e) use (&$seen): bool {
        $seen = $update['message'];

        return true;
    });
    $update = $this->updates->command('/start', 'l_42');
    $update['message']['from']['language_code'] = 'uz-UZ';
    $this->updates->postSupport($update)->assertOk();
    $mainUpdate = $this->updates->command('/start', 'l_42');
    $this->updates->post($mainUpdate)->assertOk();
    $mainStored = TelegramUpdate::query()->where('bot_id', 123456789)->sole()->payload;

    (new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, $update['update_id']))->failed(new RuntimeException('failed'));
    (new ProcessTelegramUpdateJob(123456789, $mainUpdate['update_id']))->failed(new RuntimeException('failed'));

    $supportRow = TelegramUpdate::query()->where('bot_id', UpdateFactory::SUPPORT_BOT_ID)->sole();
    $mainRow = TelegramUpdate::query()->where('bot_id', 123456789)->sole();

    expect($seen)->toMatchArray(['from' => ['language_code' => 'uz'], 'command' => 'start', 'argument' => 'l_42'])
        ->and($supportRow->status)->toBe(TelegramUpdateStatus::Failed)
        ->and($supportRow->payload['message'])->not->toHaveKey('from')
        ->and($supportRow->payload['message'])->not->toHaveKey('command')
        ->and($supportRow->payload['message'])->not->toHaveKey('argument')
        ->and($supportRow->payload['message']['kind'] ?? null)->toBe('text')
        ->and($mainRow->status)->toBe(TelegramUpdateStatus::Failed)
        ->and($mainRow->payload)->toBe($mainStored);
});

it('stores every allow-listed support command and enforces the start argument limit', function (string $command, ?string $payload, ?string $expectedCommand, ?string $expectedArgument): void {
    $stored = app(UpdateRedactor::class)->beforeSupportStore(
        $this->updates->command($command, $payload),
        'message',
        'homi_support_test',
    );

    if ($expectedCommand === null) {
        expect($stored['message'])->not->toHaveKey('command');
    } else {
        expect($stored['message']['command'] ?? null)->toBe($expectedCommand);
    }

    if ($expectedArgument === null) {
        expect($stored['message'])->not->toHaveKey('argument');
    } else {
        expect($stored['message']['argument'] ?? null)->toBe($expectedArgument);
    }
})->with([
    'start without payload' => ['/start', null, 'start', null],
    'start addressed to support bot' => ['/start@homi_support_test', 'l_42', 'start', 'l_42'],
    'start addressed to another bot' => ['/start@other_bot', 'l_42', null, null],
    'start at max 64-bit int length limit' => ['/start', 'l_'.PHP_INT_MAX, 'start', 'l_'.PHP_INT_MAX],
    'start just above max 64-bit int' => ['/start', 'l_9223372036854775808', 'start', null],
    'start over 19 digits' => ['/start', 'l_1'.str_repeat('0', 19), 'start', null],
    'start zero listing' => ['/start', 'l_0', 'start', null],
    'start leading zero' => ['/start', 'l_01', 'start', null],
    'help' => ['/help', 'ignored text', 'help', null],
    'close' => ['/close', 'ignored operator note', 'close', null],
    'block' => ['/block', 'ignored reason', 'block', null],
    'unblock' => ['/unblock', 'ignored note', 'unblock', null],
    'who' => ['/who', 'ignored extra', 'who', null],
]);

it('stores an unblock thread argument only for a configured operator in a private chat', function (): void {
    config(['telegram.support.operator_ids' => [601]]);

    $nonOperator = $this->updates->fromUser(UpdateFactory::FIRST_USER_ID)->command('/unblock', 't_5');
    $this->updates->postSupport($nonOperator)->assertOk();
    $nonOperatorRow = TelegramUpdate::query()->where('update_id', $nonOperator['update_id'])->sole();

    $operatorPrivate = $this->updates->fromUser(601)->command('/unblock', 't_5');
    $this->updates->postSupport($operatorPrivate)->assertOk();
    $operatorPrivateRow = TelegramUpdate::query()->where('update_id', $operatorPrivate['update_id'])->sole();

    $operatorGroup = (new UpdateFactory(550_000_001))->fromUser(601)->inGroup()->command('/unblock', 't_5');
    $this->updates->postSupport($operatorGroup)->assertOk();
    $operatorGroupRow = TelegramUpdate::query()->where('update_id', $operatorGroup['update_id'])->sole();

    expect($nonOperatorRow->payload['message']['command'] ?? null)->toBe('unblock')
        ->and($nonOperatorRow->payload['message'])->not->toHaveKey('argument')
        ->and($operatorPrivateRow->payload['message'])->toMatchArray(['command' => 'unblock', 'argument' => 't_5'])
        ->and($operatorGroupRow->payload['message']['command'] ?? null)->toBe('unblock')
        ->and($operatorGroupRow->payload['message'])->not->toHaveKey('argument');
});

it('resolves the processor for each bot id and returns null for unknown ids', function (): void {
    $resolver = app(UpdateProcessorResolver::class);

    expect($resolver->for(123456789))->toBeInstanceOf(UpdateProcessor::class)
        ->and($resolver->for(123456789))->not->toBeInstanceOf(SupportUpdateProcessor::class)
        ->and($resolver->for(UpdateFactory::SUPPORT_BOT_ID))->toBeInstanceOf(SupportUpdateProcessor::class)
        ->and($resolver->for(111222333))->toBeNull()
        ->and($resolver->for(0))->toBeNull();
});

it('dispatches support in handle and failed while the main processor stays separate', function (): void {
    $api = FakeBotApi::install();
    $main = new RecordingUpdateProcessor;
    app()->instance(UpdateProcessor::class, $main);

    $first = $this->updates->command('/start');
    $second = $this->updates->text();
    $third = $this->updates->fromUser(UpdateFactory::FIRST_USER_ID + 1)->text();
    $this->updates->post($first)->assertOk();
    $this->updates->postSupport($first)->assertOk();
    $this->updates->postSupport($second)->assertOk();
    $this->updates->postSupport($third)->assertOk();

    app()->call([new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, $first['update_id']), 'handle']);
    $this->travel(2)->seconds();
    app()->call([new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, $second['update_id']), 'handle']);
    (new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, $third['update_id']))->failed(new RuntimeException('failed'));
    app()->call([new ProcessTelegramUpdateJob(123456789, $first['update_id']), 'handle']);

    $api->assertSent('sendMessage', ['text' => BotText::get('support.welcome')]);
    $api->assertSent('sendMessage', ['text' => BotText::get('support.unavailable')]);
    $api->assertSent('sendMessage', ['text' => BotText::get('support.error')]);
    expect(TelegramUpdate::query()->where('bot_id', UpdateFactory::SUPPORT_BOT_ID)->where('update_id', $first['update_id'])->sole()->status)->toBe(TelegramUpdateStatus::Done)
        ->and(collect($api->bots())->uniqueStrict()->all())->toBe([TelegramBotKey::Support])
        ->and($main->updateIds())->toBe([$first['update_id']])->and($main->failedCalls)->toBe([])
        ->and(app(BotMetrics::class)->read('support_updates_processed_total'))->toBe(['result=done,type=message' => 2, 'result=failed,type=message' => 1]);
});

it('processes a pre-deploy serialized job with no acceptedBot selector', function (): void {
    $main = new RecordingUpdateProcessor;
    app()->instance(UpdateProcessor::class, $main);
    $update = $this->updates->text();
    $this->updates->post($update)->assertOk();

    $job = unserialize(serialize(new ProcessTelegramUpdateJob(123456789, $update['update_id'])));
    app()->call([$job, 'handle']);

    expect($main->updateIds())->toBe([$update['update_id']])
        ->and(TelegramUpdate::query()->sole()->status)->toBe(TelegramUpdateStatus::Done);
});

it('does not process an accepted support update as main if the id is reassigned', function (): void {
    $main = new RecordingUpdateProcessor;
    app()->instance(UpdateProcessor::class, $main);
    $update = $this->updates->text();
    $this->updates->postSupport($update)->assertOk();
    $job = Queue::pushed(ProcessTelegramUpdateJob::class)->sole();
    config(['telegram.support.token' => '', 'telegram.bot.token' => UpdateFactory::SUPPORT_TOKEN]);

    app()->call([unserialize(serialize($job)), 'handle']);

    expect($main->updateIds())->toBe([])
        ->and(TelegramUpdate::query()->sole()->error)->toBe('unknown_bot');
});

it('fails, redacts, logs and counts an unknown bot row through either job entry point without Telegram ids', function (string $entry): void {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $record) use (&$logged): void {
        $logged[] = ['level' => $record->level, 'message' => $record->message, 'context' => $record->context];
    });
    $main = new RecordingUpdateProcessor;
    app()->instance(UpdateProcessor::class, $main);
    $this->mock(SupportUpdateProcessor::class)->shouldNotReceive('process')->shouldNotReceive('failed');

    $row = TelegramUpdate::factory()->create(['bot_id' => 111222333, 'chat_id' => UpdateFactory::FIRST_USER_ID, 'from_user_id' => UpdateFactory::FIRST_USER_ID]);
    $job = new ProcessTelegramUpdateJob($row->bot_id, $row->update_id);

    if ($entry === 'handle') {
        app()->call([$job, 'handle']);
    } else {
        $job->failed(null);
    }

    $metrics = app(BotMetrics::class);
    $serializedLogs = json_encode($logged, JSON_THROW_ON_ERROR);
    expect($row->fresh()->status)->toBe(TelegramUpdateStatus::Failed)
        ->and($row->fresh()->error)->toBe('unknown_bot')
        ->and($row->fresh()->payload)->toBe(['update_id' => $row->update_id])
        ->and($main->updateIds())->toBe([])
        ->and($main->failedCalls)->toBe([])
        ->and($metrics->read('telegram_updates_unknown_bot_total'))->toBe(['_' => 1])
        ->and($metrics->read('telegram_updates_processed_total'))->toBe([])
        ->and($metrics->read('support_updates_processed_total'))->toBe([])
        ->and($logged)->toHaveCount(1)
        ->and($logged[0]['level'])->toBe('warning')
        ->and($logged[0]['message'])->toBe('telegram.update.unknown_bot')
        ->and($logged[0]['context'])->toBe(['row_id' => $row->id, 'reason' => 'unknown_bot'])
        ->and($serializedLogs)->not->toContain('111222333')
        ->and($serializedLogs)->not->toContain((string) UpdateFactory::FIRST_USER_ID);
})->with(['handle', 'failed']);

it('rejects invalid active support configuration and invalid support token even when URL or secret is blank, without leaking secrets', function (array $overrides, string $error): void {
    $mainPrev = 'main-previous-secret-0123456789-ABCDEFGHIJ';
    $supportPrev = 'support-previous-secret-ABCDEFGH-JKLMNOPQ';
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
    'disallowed chars in secret' => [['telegram.support.webhook_secret' => 'invalid secret with spaces and ! ABCDEFGH'], 'TELEGRAM_SUPPORT_WEBHOOK_SECRET'],
    'same secret' => [['telegram.support.webhook_secret' => UpdateFactory::SECRET], 'different webhook secrets'],
    'support previous secret equals main current' => [['telegram.support.webhook_secret_previous' => UpdateFactory::SECRET], 'different webhook secrets'],
    'main previous secret equals support current' => [['telegram.webhook.secret_previous' => UpdateFactory::SUPPORT_SECRET], 'different webhook secrets'],
    'same id' => [['telegram.support.token' => '123456789:different-synthetic-token'], 'different bot ids'],
    'malformed token' => [['telegram.support.token' => 'synthetic-token-without-id'], 'TELEGRAM_SUPPORT_BOT_TOKEN'],
    'same id with blank URL and secret' => [['telegram.support.token' => '123456789:different-synthetic-token', 'telegram.support.webhook_url' => '', 'telegram.support.webhook_secret' => ''], 'different bot ids'],
    'malformed token with blank URL and secret' => [['telegram.support.token' => 'synthetic-token-without-id', 'telegram.support.webhook_url' => '', 'telegram.support.webhook_secret' => ''], 'TELEGRAM_SUPPORT_BOT_TOKEN'],
    'operators' => [['telegram.support.operator_ids' => range(1, 11)], 'TELEGRAM_SUPPORT_OPERATOR_IDS'],
]);

it('accepts valid active support configuration at boot including 10 operators', function (): void {
    config(['telegram.support.operator_ids' => range(1, 10)]);

    expect(fn () => app()->getProvider(AppServiceProvider::class)->boot())->not->toThrow(Throwable::class)
        ->and(TelegramBotIdentity::for(TelegramBotKey::Support)->isConfigured())->toBeTrue();
    $this->updates->postSupport($this->updates->text())->assertOk();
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

it('skips full support validation when inactive while still checking a non-blank token', function (): void {
    config(['telegram.support.token' => '', 'telegram.support.webhook_secret' => 'short', 'telegram.support.operator_ids' => range(1, 11)]);
    expect(fn () => app()->getProvider(AppServiceProvider::class)->boot())->not->toThrow(Throwable::class);
    $this->updates->postSupport($this->updates->text())->assertForbidden();

    config(['telegram.support.token' => UpdateFactory::SUPPORT_TOKEN, 'telegram.support.webhook_url' => '', 'telegram.support.webhook_secret' => '']);
    expect(fn () => app()->getProvider(AppServiceProvider::class)->boot())->not->toThrow(Throwable::class);
    $this->updates->postSupport($this->updates->text())->assertForbidden();
});

it('queues an update of the support bot apart from the main bot\'s, also a job without the recorded bot', function (int $botId, ?TelegramBotKey $acceptedBot, string $queue): void {
    expect((new ProcessTelegramUpdateJob($botId, 1, $acceptedBot))->queue)->toBe($queue);
})->with([
    'support' => [UpdateFactory::SUPPORT_BOT_ID, TelegramBotKey::Support, 'telegram-support'],
    'support, no recorded bot' => [UpdateFactory::SUPPORT_BOT_ID, null, 'telegram-support'],
    'main' => [123456789, TelegramBotKey::Main, 'telegram'],
    'main, no recorded bot' => [123456789, null, 'telegram'],
]);

it('has one Horizon supervisor for each bot\'s queue in every environment, and none that serves both', function (): void {
    $queues = [
        (new ProcessTelegramUpdateJob(123456789, 1))->queue,
        (new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, 1))->queue,
    ];
    expect(array_keys(config('horizon.environments')))->toContain('production', 'staging', 'local')
        ->and(config('horizon.waits'))->toHaveKey("redis:{$queues[1]}");

    foreach (config('horizon.environments') as $environment => $supervisors) {
        $serving = [];

        foreach ($supervisors as $name => $overrides) {
            $supervisor = [...config("horizon.defaults.{$name}"), ...$overrides];

            foreach (array_intersect($queues, $supervisor['queue']) as $queue) {
                $serving[$queue][] = $name;
                expect($supervisor['maxProcesses'])->toBeGreaterThan(0, "{$name} on {$environment}")
                    ->and($supervisor['timeout'])->toBeGreaterThan((new ProcessTelegramUpdateJob(1, 1))->timeout, "{$name} on {$environment}");
            }
        }

        expect(array_map(count(...), $serving))->toEqual([$queues[0] => 1, $queues[1] => 1], $environment)
            ->and($serving[$queues[0]])->not->toBe($serving[$queues[1]], $environment);
    }
});
