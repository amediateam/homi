<?php

use App\Enums\Delivery\BroadcastRecipientStatus as RecipientStatus;
use App\Enums\Delivery\BroadcastStatus;
use App\Enums\Identity\BotChatState;
use App\Enums\Locale;
use App\Jobs\Delivery\SendBroadcastBatch;
use App\Jobs\Delivery\SendBroadcastMessage;
use App\Models\AccessGrant;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Delivery\BroadcastService;
use App\Services\Delivery\DeliveryPause;
use App\Services\Delivery\TelegramPacer;
use App\Services\Radar\ChatReachability;
use App\Services\Telegram\Metrics\BotMetrics;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laravel\Telescope\EntryType;
use Laravel\Telescope\IncomingEntry;
use Laravel\Telescope\Telescope;
use Tests\Support\Telegram\FakeBotApi;

function newsUser(BotChatState $state = BotChatState::Active, bool $optedIn = true): User
{
    $user = User::factory()->telegram()->create(['bot_chat_state' => $state]);
    UserSetting::factory()->for($user)->create(['service_news' => $optedIn, 'locale' => Locale::Uz]);

    return $user;
}

function runBroadcastMessage(BroadcastRecipient $recipient): SendBroadcastMessage
{
    $job = (new SendBroadcastMessage($recipient->id, $recipient->user_id))->withFakeQueueInteractions();
    $job->middleware()[0]->handle($job, fn (SendBroadcastMessage $job) => app()->call([$job, 'handle']));

    return $job;
}

it('stores the operator and three allowed HTML messages and counts decoded UTF-16 units', function (): void {
    $ru = '<b><em>News &amp; updates</em></b> <a href="https://t.me/homi?x=1&amp;y=2"><tg-spoiler>Open</tg-spoiler></a>';
    $en = '<code>'.str_repeat('&#x1F600;', 2048).'</code>';
    $this->artisan('telegram:broadcast', [
        'action' => 'draft', '--audience' => 'service_news', '--by' => 'operator', '--ru' => $ru, '--uz' => 'Yangilik', '--en' => $en,
    ])->assertSuccessful();

    $broadcast = Broadcast::query()->sole();
    expect($broadcast->created_by)->toBe('operator')
        ->and($broadcast->texts)->toBe(['ru' => $ru, 'uz' => 'Yangilik', 'en' => $en])
        ->and($broadcast->status)->toBe(BroadcastStatus::Draft);
});

it('refuses a draft with a reason and stores no text', function (string $text, string $reason): void {
    $this->artisan('telegram:broadcast', [
        'action' => 'draft', '--audience' => 'service_news', '--by' => 'operator', '--ru' => $text, '--uz' => 'Yangilik', '--en' => 'News',
    ])->expectsOutputToContain($reason)->assertFailed();

    expect(Broadcast::query()->count())->toBe(0);
})->with([
    'tag' => ['<img src="https://t.me/homi">', 'unsupported tag or attribute'],
    'attribute' => ['<b onclick="x">Plain</b>', 'unsupported tag or attribute'],
    'host' => ['<a href="https://example.test/news">News</a>', 'link is outside the allow-list'],
    'scheme' => ['<a href="http://t.me/homi">News</a>', 'link is outside the allow-list'],
    'misnested' => ['<b><i>News</b></i>', 'mismatched tags'],
    'unsupported entity' => ['News &nbsp; updates', 'malformed HTML'],
    'too long' => [str_repeat('a', 4097), '4096'],
    'numeric supplementary character' => [str_repeat('&#128512;', 2049), '4096'],
]);

it('recounts at confirm, consumes a token once and builds only the reachable opted-in audience without granting access', function (): void {
    Queue::fake();
    config(['access.max_seats' => 5]);
    $eligible = newsUser();
    newsUser(optedIn: false);
    newsUser(BotChatState::Blocked);
    AccessGrant::factory()->for(newsUser())->blocked()->create();

    $broadcast = Broadcast::factory()->create();
    expect(Artisan::call('telegram:broadcast', ['action' => 'dry-run', 'id' => $broadcast->id, '--by' => 'operator']))->toBe(0);
    $output = Artisan::output();
    expect($output)->toContain('Dry run: 1');
    expect(preg_match('/Confirmation token: ([a-f0-9]{64})/', $output, $matches))->toBe(1);
    $token = $matches[1];
    expect($broadcast->refresh()->confirm_token_hash)->toBe(hash('sha256', $token));

    $later = newsUser();
    $this->artisan('telegram:broadcast', ['action' => 'confirm', 'id' => $broadcast->id, '--by' => 'operator', '--token' => $token, '--i-understand' => true])
        ->expectsOutputToContain('Dry run: 1')->expectsOutputToContain('Starting audience: 2')->assertSuccessful();

    expect(BroadcastRecipient::query()->pluck('user_id')->all())->toBe([$eligible->id, $later->id])
        ->and(Broadcast::query()->sole()->confirm_token_hash)->toBeNull()
        ->and(AccessGrant::query()->count())->toBe(1);
    Queue::assertPushed(SendBroadcastBatch::class, 1);

    $this->artisan('telegram:broadcast', ['action' => 'confirm', 'id' => $broadcast->id, '--by' => 'operator', '--token' => $token, '--i-understand' => true])
        ->assertFailed();
    Queue::assertPushed(SendBroadcastBatch::class, 1);
});

it('refuses a wrong, expired or unacknowledged token', function (string $failure): void {
    Queue::fake();
    $this->freezeSecond();
    $broadcast = Broadcast::factory()->create();
    $token = app(BroadcastService::class)->dryRun($broadcast->id)['token'];

    if ($failure === 'expired') {
        $this->travel(30)->minutes();
    }

    $this->artisan('telegram:broadcast', [
        'action' => 'confirm', 'id' => $broadcast->id, '--by' => 'operator',
        '--token' => $failure === 'wrong' ? str_repeat('0', 64) : $token, '--i-understand' => $failure !== 'unacknowledged',
    ])->assertFailed();

    expect($broadcast->refresh()->status)->toBe(BroadcastStatus::Counted);
    Queue::assertNothingPushed();
})->with(['wrong', 'expired', 'unacknowledged']);

it('refuses confirmation in production when switched off', function (): void {
    Queue::fake();
    $broadcast = Broadcast::factory()->create();
    $token = app(BroadcastService::class)->dryRun($broadcast->id)['token'];
    app()->instance('env', 'production');
    config(['telegram.broadcast_enabled' => false]);

    $this->artisan('telegram:broadcast', ['action' => 'confirm', 'id' => $broadcast->id, '--by' => 'operator', '--token' => $token, '--i-understand' => true])
        ->expectsOutputToContain('disabled in production')->assertFailed();

    expect($broadcast->refresh()->status)->toBe(BroadcastStatus::Counted);
    Queue::assertNothingPushed();
});

it('dispatches at most one hundred recipient jobs and delays the next batch until the first drains', function (): void {
    Queue::fake();
    $broadcast = Broadcast::factory()->create(['status' => BroadcastStatus::Running]);
    BroadcastRecipient::factory()->for($broadcast)->count(101)->create();

    (new SendBroadcastBatch($broadcast->id, 0))->handle();
    Queue::assertPushedOn('notifications', SendBroadcastMessage::class);
    Queue::assertPushed(SendBroadcastMessage::class, 100);
    $next = Queue::pushed(SendBroadcastBatch::class)->sole();
    expect($next->delay)->toBe(10);

    $next->handle();
    Queue::assertPushed(SendBroadcastMessage::class, 100);

    BroadcastRecipient::query()->where('id', '<=', $next->afterId)->update(['status' => RecipientStatus::Sent]);
    $next->handle();
    Queue::assertPushed(SendBroadcastMessage::class, 101);
    BroadcastRecipient::query()->update(['status' => RecipientStatus::Sent]);
    Queue::pushed(SendBroadcastBatch::class)->last()->handle();
    expect($broadcast->refresh()->status)->toBe(BroadcastStatus::Done);
});

it('sends in the current locale and claims a recipient only once, including during the first call', function (): void {
    $broadcast = Broadcast::factory()->create(['status' => BroadcastStatus::Running]);
    $recipient = BroadcastRecipient::factory()->for($broadcast)->for(newsUser())->create();
    $bot = FakeBotApi::install()->during('sendMessage', function () use ($recipient): void {
        expect($recipient->refresh()->status)->toBe(RecipientStatus::Sending);
        runBroadcastMessage($recipient);
    });

    runBroadcastMessage($recipient);
    runBroadcastMessage($recipient);

    $bot->assertSent('sendMessage', ['text' => $broadcast->texts['uz'], 'parse_mode' => 'HTML']);
    expect($bot->methods())->toBe(['sendMessage'])
        ->and($recipient->refresh()->status)->toBe(RecipientStatus::Sent)
        ->and($recipient->message_id)->toBeGreaterThan(0);
});

it('rechecks opt-out, chat state and access after the audience has been built', function (string $reason): void {
    $broadcast = Broadcast::factory()->create(['status' => BroadcastStatus::Running]);
    $user = newsUser();
    $recipient = BroadcastRecipient::factory()->for($broadcast)->for($user)->create();
    match ($reason) {
        'opted out' => $user->settings()->update(['service_news' => false]),
        'blocked chat' => app(ChatReachability::class)->markBlocked($user, 'user_blocked'),
        'access refused' => AccessGrant::factory()->for($user)->blocked()->create(),
    };
    $bot = FakeBotApi::install();

    runBroadcastMessage($recipient);

    $bot->assertNothingSent();
    expect($recipient->refresh()->status)->toBe(RecipientStatus::Skipped);
})->with(['opted out', 'blocked chat', 'access refused']);

it('records unknown after an ambiguous call and never sends it again', function (array|string $answer): void {
    $broadcast = Broadcast::factory()->create(['status' => BroadcastStatus::Running]);
    $recipient = BroadcastRecipient::factory()->for($broadcast)->for(newsUser())->create();
    $bot = FakeBotApi::install()->answer('sendMessage', $answer);

    runBroadcastMessage($recipient)->assertNotReleased();
    runBroadcastMessage($recipient);

    expect($recipient->refresh()->status)->toBe(RecipientStatus::Unknown)
        ->and($bot->methods())->toBe(['sendMessage'])
        ->and(app(BotMetrics::class)->read('broadcast_recipients_total'))->toBe(['status=unknown' => 1]);
})->with([
    'server error' => [FakeBotApi::serverError()],
    'transport failure' => [FakeBotApi::connectionFailure()],
    'malformed success' => [FakeBotApi::ok([])],
    'request timeout response' => [FakeBotApi::error(408, 'Request timeout')],
]);

it('returns a definite 429 to pending and retries via middleware but marks an unreachable chat blocked', function (): void {
    $broadcast = Broadcast::factory()->create(['status' => BroadcastStatus::Running]);
    $user = newsUser();
    $recipient = BroadcastRecipient::factory()->for($broadcast)->for($user)->create();
    $bot = FakeBotApi::install()->answer('sendMessage', FakeBotApi::tooManyRequests(3), FakeBotApi::blocked());

    runBroadcastMessage($recipient)->assertReleased(3);
    expect($recipient->refresh()->status)->toBe(RecipientStatus::Pending);
    $this->travel(3)->seconds();
    runBroadcastMessage($recipient)->assertNotReleased();

    expect($recipient->refresh()->status)->toBe(RecipientStatus::Blocked)
        ->and($user->refresh()->bot_chat_state)->toBe(BotChatState::Blocked)
        ->and($bot->methods())->toBe(['sendMessage', 'sendMessage']);
});

it('holds broadcast sends while DeliveryPause is on', function (): void {
    $broadcast = Broadcast::factory()->create(['status' => BroadcastStatus::Running]);
    $recipient = BroadcastRecipient::factory()->for($broadcast)->for(newsUser())->create();
    $bot = FakeBotApi::install();
    app(DeliveryPause::class)->on();

    runBroadcastMessage($recipient)->assertReleased(60);

    expect($recipient->refresh()->status)->toBe(RecipientStatus::Pending);
    $bot->assertNothingSent();
});

it('pauses a running broadcast and resumes only pending rows', function (): void {
    Queue::fake();
    $broadcast = Broadcast::factory()->create(['status' => BroadcastStatus::Running]);
    $pending = BroadcastRecipient::factory()->for($broadcast)->for(newsUser())->create();
    foreach ([RecipientStatus::Sending, RecipientStatus::Unknown, RecipientStatus::Sent, RecipientStatus::Failed, RecipientStatus::Blocked, RecipientStatus::Skipped] as $status) {
        BroadcastRecipient::factory()->for($broadcast)->for(newsUser())->create(['status' => $status, 'attempted_at' => now()->subMinutes(3)]);
    }
    $bot = FakeBotApi::install();

    $this->artisan('telegram:broadcast', ['action' => 'pause', 'id' => $broadcast->id, '--by' => 'operator'])->assertSuccessful();
    runBroadcastMessage($pending);
    $bot->assertNothingSent();
    expect($broadcast->refresh()->status)->toBe(BroadcastStatus::Paused);
    Queue::assertNothingPushed();

    $this->artisan('telegram:broadcast', ['action' => 'resume', 'id' => $broadcast->id, '--by' => 'operator'])->assertSuccessful();
    (new SendBroadcastBatch($broadcast->id, 0))->handle();
    Queue::assertNotPushed(SendBroadcastMessage::class);
    Queue::pushed(SendBroadcastBatch::class)->sole()->handle();
    Queue::assertPushed(SendBroadcastMessage::class, fn (SendBroadcastMessage $job): bool => $job->recipientId === $pending->id);
    Queue::assertPushed(SendBroadcastMessage::class, 1);
    $this->artisan('telegram:broadcast', ['action' => 'status', 'id' => $broadcast->id])
        ->expectsOutputToContain('sending: 1')->expectsOutputToContain('unknown: 1')->assertSuccessful();
});

it('uses the broadcast share inside the global and per-user reservations', function (): void {
    $this->freezeSecond();
    config(['telegram.pacing.global_per_second' => 25]);
    $pacer = app(TelegramPacer::class);

    foreach (range(1, 10) as $id) {
        expect($pacer->reserve($id, broadcast: true)->allowed)->toBeTrue();
    }

    expect($pacer->reserve(11, broadcast: true)->cause)->toBe('broadcast')
        ->and($pacer->reserve(1)->cause)->toBe('chat');

    foreach (range(11, 25) as $id) {
        expect($pacer->reserve($id)->allowed)->toBeTrue();
    }

    expect($pacer->reserve(26)->cause)->toBe('global');
});

it('clamps the configured share', function (int $configured, int $expected): void {
    config(['delivery.broadcast_rate' => $configured]);

    expect(TelegramPacer::broadcastRate())->toBe($expected);
})->with([[0, 1], [10, 10], [30, 20]]);

it('keeps message text and confirmation tokens out of logs and Telescope', function (): void {
    Log::spy();
    config(['telescope.record_all' => true]);
    $text = 'SENSITIVE_BROADCAST_TEST_COPY';
    $broadcast = app(BroadcastService::class)->draft('service_news', ['ru' => $text, 'uz' => $text, 'en' => $text], 'operator');
    $broadcast->update(['status' => BroadcastStatus::Running]);
    $recipient = BroadcastRecipient::factory()->for($broadcast)->for(newsUser())->create();
    FakeBotApi::install()->answer('sendMessage', FakeBotApi::error(400, $text));

    runBroadcastMessage($recipient)->assertNotFailed();

    expect($recipient->refresh()->status)->toBe(RecipientStatus::Failed);
    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('info');

    $entries = [
        EntryType::COMMAND => ['command' => 'telegram:broadcast', 'options' => ['ru' => $text, 'token' => 'plaintext-token']],
        EntryType::QUERY => ['sql' => "insert into broadcasts (texts) values ('{$text}')"],
        EntryType::CLIENT_REQUEST => ['uri' => 'https://api.telegram.org/bot-test/sendMessage', 'payload' => ['text' => $text]],
        EntryType::CACHE => ['key' => 'homi-cache-tg:pace:broadcast:42'],
        EntryType::REDIS => ['command' => 'get homi-cache-tg:pace:broadcast:42'],
    ];

    foreach ($entries as $type => $content) {
        $entry = IncomingEntry::make($content)->type($type);
        expect(collect(Telescope::$filterUsing)->every(fn (callable $filter): bool => $filter($entry)))->toBeFalse();
    }
});
