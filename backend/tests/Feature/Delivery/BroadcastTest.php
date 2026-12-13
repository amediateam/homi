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
    'link title' => ['<a title="https://t.me/homi">x</a>', 'unsupported tag or attribute'],
    'link onclick' => ['<a onclick="https://t.me/homi">x</a>', 'unsupported tag or attribute'],
    'host' => ['<a href="https://example.test/news">News</a>', 'link is outside the allow-list'],
    'scheme' => ['<a href="http://t.me/homi">News</a>', 'link is outside the allow-list'],
    'misnested' => ['<b><i>News</b></i>', 'mismatched tags'],
    'unsupported entity' => ['News &nbsp; updates', 'malformed HTML'],
    'too long' => [str_repeat('a', 4097), '4096'],
    'numeric supplementary character' => [str_repeat('&#128512;', 2049), '4096'],
    'nested blockquote' => ['<blockquote>News <blockquote>quoted</blockquote></blockquote>', 'unsupported tag nesting'],
    'pre inside blockquote' => ['<blockquote><pre>code</pre></blockquote>', 'unsupported tag nesting'],
]);

it('allows the inline tags inside a blockquote', function (): void {
    $ru = '<blockquote>Read <a href="https://t.me/homi">more</a>, <b>bold</b> <strong>strong</strong> <i>i</i> <em>em</em> '
        .'<u>u</u> <s>s</s> <code>code</code> <tg-spoiler>secret</tg-spoiler> <a href="https://t.me/homi"><b>both</b></a></blockquote>';

    $this->artisan('telegram:broadcast', [
        'action' => 'draft', '--audience' => 'service_news', '--by' => 'operator', '--ru' => $ru, '--uz' => 'Yangilik', '--en' => 'News',
    ])->assertSuccessful();

    expect(Broadcast::query()->sole()->texts['ru'])->toBe($ru);
});

it('refuses a draft whose Uzbek or English text is invalid, naming that locale', function (string $locale): void {
    $texts = ['--ru' => 'Новости', '--uz' => 'Yangilik', '--en' => 'News'];
    $texts["--{$locale}"] = '<img src="https://t.me/homi">';

    $this->artisan('telegram:broadcast', ['action' => 'draft', '--audience' => 'service_news', '--by' => 'operator', ...$texts])
        ->expectsOutputToContain("{$locale}: unsupported tag or attribute")->assertFailed();

    expect(Broadcast::query()->count())->toBe(0);
})->with(['uz', 'en']);

it('refuses a draft without an operator handle', function (): void {
    $this->artisan('telegram:broadcast', ['action' => 'draft', '--audience' => 'service_news', '--ru' => 'Новости', '--uz' => 'Yangilik', '--en' => 'News'])
        ->expectsOutputToContain('--by')->assertFailed();

    expect(Broadcast::query()->count())->toBe(0);
});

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

it('refuses confirmation outside local and testing while switched off', function (string $environment): void {
    Queue::fake();
    $broadcast = Broadcast::factory()->create();
    $token = app(BroadcastService::class)->dryRun($broadcast->id)['token'];
    app()->instance('env', $environment);
    config(['telegram.broadcast_enabled' => false]);

    $this->artisan('telegram:broadcast', ['action' => 'confirm', 'id' => $broadcast->id, '--token' => $token, '--i-understand' => true, '--by' => 'operator'])
        ->expectsOutputToContain('switched off')->assertFailed();

    expect($broadcast->refresh()->status)->toBe(BroadcastStatus::Counted)
        ->and($broadcast->confirm_token_hash)->not->toBeNull();
    Queue::assertNothingPushed();

    config(['telegram.broadcast_enabled' => true]);
    $this->artisan('telegram:broadcast', ['action' => 'confirm', 'id' => $broadcast->id, '--token' => $token, '--i-understand' => true, '--by' => 'operator'])
        ->assertSuccessful();
    expect($broadcast->refresh()->status)->toBe(BroadcastStatus::Done);
})->with(['production', 'staging']);

it('asks for the token with a hidden prompt when --token is omitted', function (): void {
    Queue::fake();
    newsUser();
    $broadcast = Broadcast::factory()->create();
    $token = app(BroadcastService::class)->dryRun($broadcast->id)['token'];

    $this->artisan('telegram:broadcast', ['action' => 'confirm', 'id' => $broadcast->id, '--i-understand' => true, '--by' => 'operator'])
        ->expectsQuestion('Confirmation token', $token)
        ->expectsOutputToContain('Starting audience: 1')->assertSuccessful();

    expect($broadcast->refresh()->status)->toBe(BroadcastStatus::Running);
    Queue::assertPushed(SendBroadcastBatch::class, 1);
});

it('stops a confirmed broadcast at its first batch when switched off after confirm, leaving the rows pending', function (): void {
    Queue::fake();
    Log::spy();
    $broadcast = Broadcast::factory()->create(['status' => BroadcastStatus::Running]);
    BroadcastRecipient::factory()->for($broadcast)->count(3)->create();
    app()->instance('env', 'staging');
    config(['telegram.broadcast_enabled' => false]);

    (new SendBroadcastBatch($broadcast->id, 0))->handle();

    expect($broadcast->refresh()->status)->toBe(BroadcastStatus::Paused)
        ->and(BroadcastRecipient::query()->where('status', RecipientStatus::Pending)->count())->toBe(3);
    Queue::assertNothingPushed();
    Log::shouldHaveReceived('warning')->with('broadcast_switched_off', ['broadcast_id' => $broadcast->id])->once();
});

it('stops a running chain at the recipient job when switched off, leaving its row pending and sending nothing', function (): void {
    Log::spy();
    $broadcast = Broadcast::factory()->create(['status' => BroadcastStatus::Running]);
    $recipients = BroadcastRecipient::factory()->for($broadcast)->count(2)->sequence(fn () => ['user_id' => newsUser()->id])->create();
    $bot = FakeBotApi::install();
    app()->instance('env', 'staging');
    config(['telegram.broadcast_enabled' => false]);

    runBroadcastMessage($recipients[0]);
    runBroadcastMessage($recipients[1]);

    $bot->assertNothingSent();
    expect($broadcast->refresh()->status)->toBe(BroadcastStatus::Paused)
        ->and($recipients[0]->refresh()->status)->toBe(RecipientStatus::Pending)
        ->and($recipients[1]->refresh()->status)->toBe(RecipientStatus::Pending);
    Log::shouldHaveReceived('warning')->with('broadcast_switched_off', ['broadcast_id' => $broadcast->id])->once();
});

it('refuses to resume while switched off and keeps the broadcast paused', function (): void {
    Queue::fake();
    $broadcast = Broadcast::factory()->create(['status' => BroadcastStatus::Paused]);
    app()->instance('env', 'staging');
    config(['telegram.broadcast_enabled' => false]);

    $this->artisan('telegram:broadcast', ['action' => 'resume', 'id' => $broadcast->id, '--by' => 'operator'])
        ->expectsOutputToContain('switched off')->assertFailed();

    expect($broadcast->refresh()->status)->toBe(BroadcastStatus::Paused);
    Queue::assertNothingPushed();
});

it('lets the switch alone in local and testing', function (string $environment): void {
    expect(BroadcastService::switchedOff())->toBeFalse();
    app()->instance('env', $environment);
    config(['telegram.broadcast_enabled' => false]);

    expect(BroadcastService::switchedOff())->toBeFalse();
    app()->instance('env', 'staging');
    expect(BroadcastService::switchedOff())->toBeTrue();
})->with(['local', 'testing']);

it('dispatches at most one hundred recipient jobs and delays the next batch until the first drains', function (): void {
    Queue::fake();
    $broadcast = Broadcast::factory()->create(['status' => BroadcastStatus::Running]);
    BroadcastRecipient::factory()->for($broadcast)->count(101)->create();

    (new SendBroadcastBatch($broadcast->id, 0))->handle();
    Queue::assertPushedOn('notifications', SendBroadcastMessage::class);
    Queue::assertPushed(SendBroadcastMessage::class, 100);
    $next = Queue::pushed(SendBroadcastBatch::class)->sole();
    expect($next->delay)->toBe(10)
        ->and(Queue::pushed(SendBroadcastMessage::class)->map(fn (SendBroadcastMessage $job): mixed => $job->delay)->all())
        ->toBe(array_merge(...array_map(fn (int $second): array => array_fill(0, 10, $second), range(0, 9))));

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

it('takes the smaller of the configured share and the global rate less 15, never below one', function (int $configured, int $global, int $expected): void {
    config(['delivery.broadcast_rate' => $configured, 'telegram.pacing.global_per_second' => $global]);

    expect(TelegramPacer::broadcastRate())->toBe($expected);
})->with([
    'zero' => [0, 25, 1],
    'default' => [10, 25, 10],
    'above the headroom' => [30, 25, 10],
    'small configured share' => [4, 28, 4],
    'large global rate' => [20, 28, 13],
    'global rate of 10' => [10, 10, 1],
]);

it('gives each recipient job of a window its own delay at the effective share', function (int $global, int $lastDelay, int $windowDelay): void {
    Queue::fake();
    config(['telegram.pacing.global_per_second' => $global]);
    $broadcast = Broadcast::factory()->create(['status' => BroadcastStatus::Running]);
    BroadcastRecipient::factory()->for($broadcast)->count(12)->create();

    (new SendBroadcastBatch($broadcast->id, 0))->handle();

    $delays = Queue::pushed(SendBroadcastMessage::class)->map(fn (SendBroadcastMessage $job): mixed => $job->delay)->values()->all();
    $rate = TelegramPacer::broadcastRate();
    expect($delays)->toBe(array_map(fn (int $index): int => intdiv($index, $rate), range(0, 11)))
        ->and(end($delays))->toBe($lastDelay)
        ->and(Queue::pushed(SendBroadcastBatch::class)->sole()->delay)->toBe($windowDelay);
})->with([
    'share 10' => [25, 1, 10],
    'share 1' => [10, 11, 100],
]);

it('pauses a stalled broadcast after 60 waits for its window', function (): void {
    Queue::fake();
    Log::spy();
    $broadcast = Broadcast::factory()->create(['status' => BroadcastStatus::Running]);
    $cursor = BroadcastRecipient::factory()->for($broadcast)->count(6)->create()[4]->id;
    $broadcast->update(['dispatch_cursor' => $cursor]);

    (new SendBroadcastBatch($broadcast->id, 0, $cursor, SendBroadcastBatch::MAX_WAITS - 1))->handle();
    $wait = Queue::pushed(SendBroadcastBatch::class)->sole();
    expect($wait->waits)->toBe(SendBroadcastBatch::MAX_WAITS)
        ->and($broadcast->refresh()->status)->toBe(BroadcastStatus::Running);

    $wait->handle();

    expect($broadcast->refresh()->status)->toBe(BroadcastStatus::Paused);
    Queue::assertPushed(SendBroadcastBatch::class, 1);
    Queue::assertNotPushed(SendBroadcastMessage::class);
    Log::shouldHaveReceived('warning')->with('broadcast_stalled', ['broadcast_id' => $broadcast->id])->once();
});

it('starts the wait count again once the window moves on', function (): void {
    Queue::fake();
    $broadcast = Broadcast::factory()->create(['status' => BroadcastStatus::Running, 'dispatch_cursor' => 0]);
    BroadcastRecipient::factory()->for($broadcast)->count(2)->create();

    (new SendBroadcastBatch($broadcast->id, 0, 0, 40))->handle();

    expect(Queue::pushed(SendBroadcastBatch::class)->sole()->waits)->toBe(0);
});

it('pauses the broadcast when its batch job fails, but not a chain resumed since', function (): void {
    Log::spy();
    $broadcast = Broadcast::factory()->create(['status' => BroadcastStatus::Running, 'dispatch_generation' => 2]);

    (new SendBroadcastBatch($broadcast->id, 1))->failed(new RuntimeException('old chain'));
    expect($broadcast->refresh()->status)->toBe(BroadcastStatus::Running);

    (new SendBroadcastBatch($broadcast->id, 2))->failed(new RuntimeException('current chain'));
    expect($broadcast->refresh()->status)->toBe(BroadcastStatus::Paused);
    Log::shouldHaveReceived('warning')->with('broadcast_batch_failed', ['broadcast_id' => $broadcast->id])->once();
});

it('returns the recipient to pending and pauses the broadcast on a bot-wide 401 or 404', function (array $answer): void {
    $broadcast = Broadcast::factory()->create(['status' => BroadcastStatus::Running]);
    $recipient = BroadcastRecipient::factory()->for($broadcast)->for(newsUser())->create();
    $other = BroadcastRecipient::factory()->for($broadcast)->for(newsUser())->create();
    $bot = FakeBotApi::install()->answer('sendMessage', $answer);

    runBroadcastMessage($recipient)->assertNotFailed();
    runBroadcastMessage($other);

    expect($recipient->refresh()->status)->toBe(RecipientStatus::Pending)
        ->and($other->refresh()->status)->toBe(RecipientStatus::Pending)
        ->and($broadcast->refresh()->status)->toBe(BroadcastStatus::Paused)
        ->and($bot->methods())->toBe(['sendMessage']);
})->with([
    '401' => [FakeBotApi::unauthorized()],
    '404' => [FakeBotApi::error(404, 'Not Found')],
]);

it('stamps each recipient row and purges it 90 days later through the operational purge', function (): void {
    Queue::fake();
    $this->freezeSecond();
    newsUser();
    $broadcast = Broadcast::factory()->create();
    $token = app(BroadcastService::class)->dryRun($broadcast->id)['token'];
    app(BroadcastService::class)->confirm($broadcast->id, $token, true);
    $row = BroadcastRecipient::query()->sole();
    expect($row->created_at?->equalTo(now()))->toBeTrue();

    $this->travel(90)->days();
    $this->artisan('privacy:purge-operational')->assertSuccessful();
    expect(BroadcastRecipient::query()->count())->toBe(1);

    $this->travel(1)->seconds();
    $this->artisan('privacy:purge-operational')->assertSuccessful();
    expect(BroadcastRecipient::query()->count())->toBe(0)
        ->and(Broadcast::query()->count())->toBe(1);
});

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
