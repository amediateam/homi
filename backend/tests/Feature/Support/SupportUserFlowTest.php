<?php

use App\Enums\Analytics\ActionChannel;
use App\Enums\Locale;
use App\Enums\Support\ChatState;
use App\Enums\Telegram\TelegramBotKey;
use App\Enums\TelegramUpdateStatus;
use App\Events\Telegram\ChatUnreachable;
use App\Exceptions\Delivery\SendDeferred;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\ActionLogEntry;
use App\Models\SupportOperator;
use App\Models\SupportRelay;
use App\Models\SupportThread;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Delivery\SupportSender;
use App\Services\Delivery\TelegramPacer;
use App\Services\Telegram\Metrics\BotMetrics;
use App\Telegram\Client\Exceptions\Unauthorized;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Rendering\BotText;
use App\Telegram\Updates\UpdateProcessingFailed;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Bot\ActionLogTestDatabase;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\StringNumbersArrayStore;
use Tests\Support\Telegram\SupportFlow;
use Tests\Support\Telegram\UpdateFactory;

beforeEach(function (): void {
    SupportFlow::configure();
    Queue::fake();
    $this->api = FakeBotApi::install();
    $this->updates = new UpdateFactory;
});

it('opens a support thread from a listing start payload without relaying', function (): void {
    SupportFlow::run($this, $this->updates, $this->updates->command('/start', 'l_51358'));

    expect(SupportThread::query()->sole()->listing_number)->toBe(51358);
    $this->api->assertSent('sendMessage', ['text' => BotText::get('support.welcome')]);
    $this->api->assertNotSent('copyMessage');

    $this->travel(2)->seconds();
    SupportFlow::run($this, $this->updates, $this->updates->text());
    $this->api->assertSent('sendMessage', fn (array $params): bool => $params['chat_id'] === 601 && str_contains($params['text'], '51358'));
    $this->api->assertSent('sendMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'text' => BotText::get('support.received')]);

    $this->travel(2)->seconds();
    SupportFlow::run($this, $this->updates->fromUser(701), $this->updates->command('/start', 'l_abc'));
    expect(SupportThread::query()->where('telegram_chat_id', 701)->sole()->listing_number)->toBeNull();
});

it('clears the thread listing number on a plain start command so later headers are not stale', function (): void {
    SupportFlow::run($this, $this->updates, $this->updates->command('/start', 'l_51358'));
    expect(SupportThread::query()->sole()->listing_number)->toBe(51358);

    $this->travel(2)->seconds();
    SupportFlow::run($this, $this->updates, $this->updates->text());
    $this->api->assertSent('sendMessage', fn (array $params): bool => $params['chat_id'] === 601 && str_contains($params['text'], '51358'));

    $this->travel(31)->minutes();
    SupportFlow::run($this, $this->updates, $this->updates->command('/start'));
    expect(SupportThread::query()->sole()->listing_number)->toBeNull();

    $this->travel(2)->seconds();
    $before = count($this->api->calls());
    SupportFlow::run($this, $this->updates, $this->updates->text());
    $laterHeaders = collect(array_slice($this->api->calls(), $before))
        ->filter(fn (array $call): bool => $call[0] === 'sendMessage' && $call[1]['chat_id'] === 601)
        ->values();

    expect($laterHeaders)->toHaveCount(1)
        ->and($laterHeaders[0][1]['text'])->not->toContain('51358');
});

it('copies to each operator and applies the header and receipt gaps', function (): void {
    SupportFlow::run($this, $this->updates, $this->updates->text());
    expect(SupportRelay::query()->count())->toBe(4)
        ->and($this->api->methods())->toBe(['sendMessage', 'sendMessage', 'copyMessage', 'copyMessage', 'sendMessage']);
    $this->api->assertSent('sendMessage', ['text' => BotText::get('support.received')]);

    $this->travel(2)->seconds();
    SupportFlow::run($this, $this->updates, $this->updates->photo());
    expect(SupportRelay::query()->count())->toBe(6)
        ->and(array_slice($this->api->methods(), 5))->toBe(['copyMessage', 'copyMessage']);

    $this->travel(31)->minutes();
    SupportFlow::run($this, $this->updates, $this->updates->text());
    expect(SupportRelay::query()->count())->toBe(10)
        ->and(array_count_values($this->api->methods())['sendMessage'])->toBe(5);

    $this->travel(13)->hours();
    SupportFlow::run($this, $this->updates, $this->updates->text());
    expect(array_count_values($this->api->methods())['sendMessage'])->toBe(8);
});

it('releases once between the header and copy for one operator', function (): void {
    $this->freezeTime();
    config(['telegram.support.operator_ids' => [601]]);
    $update = $this->updates->text();
    $this->updates->postSupport($update)->assertOk();
    $job = new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, $update['update_id']);
    $job->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $job->assertReleased(1);
    expect($this->api->methods())->toBe(['sendMessage'])
        ->and(SupportRelay::query()->sole()->purpose)->toBe('header');

    $this->travel(1)->second();
    $job->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $job->assertNotReleased();
    expect($this->api->methods())->toBe(['sendMessage', 'copyMessage', 'sendMessage'])
        ->and(SupportRelay::query()->orderBy('id')->pluck('purpose')->all())->toBe(['header', 'message']);
});

it('measures the receipt gap from the relay even when the previous receipt was delayed', function (): void {
    $this->freezeTime();
    config(['telegram.support.operator_ids' => [601]]);
    $receipt = ['chat_id' => UpdateFactory::FIRST_USER_ID, 'text' => BotText::get('support.received')];
    $this->api->during('sendMessage', function (array $params) use ($receipt): void {
        if ($params['chat_id'] === $receipt['chat_id'] && $params['text'] === $receipt['text']) {
            $this->travel(2)->minutes();
        }
    });

    SupportFlow::run($this, $this->updates, $this->updates->text());
    $relayedAt = SupportRelay::query()->where('purpose', 'message')->sole()->created_at;
    $this->travelTo($relayedAt->addHours(12)->addSecond());
    SupportFlow::run($this, $this->updates, $this->updates->text());

    expect(collect($this->api->calls())->where('1.chat_id', $receipt['chat_id'])->where('1.text', $receipt['text'])->count())->toBe(2);
});

it('resumes a definite refusal without repeating a prior copy or an ambiguous send', function (bool $ambiguous): void {
    $this->api->answer('copyMessage', $ambiguous ? FakeBotApi::connectionFailure() : FakeBotApi::ok(['message_id' => 9001]), FakeBotApi::tooManyRequests(1));
    SupportFlow::run($this, $this->updates, $this->updates->text());

    $copies = collect($this->api->calls())->where('0', 'copyMessage');

    expect($copies->pluck('1.chat_id')->all())->toBe([601, 602, 602])
        ->and(SupportRelay::query()->count())->toBe($ambiguous ? 3 : 4);
})->with([false, true]);

it('applies the hourly limit and notifies once', function (): void {
    config(['telegram.support.operator_ids' => [601]]);
    for ($index = 0; $index < 22; $index++) {
        SupportFlow::run($this, $this->updates, $this->updates->text());
        $this->travel(2)->seconds();
    }

    expect(array_count_values($this->api->methods())['copyMessage'])->toBe(20)
        ->and(collect($this->api->calls())->where('1.text', BotText::get('support.too_many'))->count())->toBe(1);
});

it('leaves groups and tracks private bot membership for users and operators', function (): void {
    SupportFlow::run($this, $this->updates->inGroup(), $this->updates->text());
    $this->api->assertSent('leaveChat', ['chat_id' => UpdateFactory::GROUP_ID]);
    expect(SupportThread::query()->count())->toBe(0);

    $this->updates = new UpdateFactory(500_000_100);
    SupportFlow::run($this, $this->updates, $this->updates->command('/start'));
    SupportFlow::run($this, $this->updates, $this->updates->myChatMember('kicked'));
    expect(SupportThread::query()->sole()->chat_state->value)->toBe('blocked');
    SupportFlow::run($this, $this->updates, $this->updates->myChatMember('member'));
    expect(SupportThread::query()->sole()->chat_state->value)->toBe('active');
    SupportFlow::run($this, $this->updates->fromUser(601), $this->updates->myChatMember('kicked'));
    expect(SupportOperator::query()->sole()->chat_state->value)->toBe('blocked');
});

it('uses supported languages and the linked user preference', function (string $language, string $locale, bool $linked): void {
    if ($linked) {
        $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
        UserSetting::factory()->for($user)->create(['locale' => Locale::from($locale)]);
    }

    SupportFlow::run($this, $this->updates->fromUser(languageCode: $language), $this->updates->command('/start'));
    expect(SupportThread::query()->sole()->locale->value)->toBe($locale)
        ->and(User::query()->count())->toBe((int) $linked);
    $this->api->assertSent('sendMessage', ['text' => BotText::get('support.welcome', locale: $locale)]);
})->with([['uz-UZ', 'uz', false], ['en-GB', 'en', false], ['de', 'ru', false], ['ru', 'uz', true]]);

it('keeps reaching other operators and never dispatches the main-bot unreachable event', function (): void {
    Event::fake([ChatUnreachable::class]);
    $this->api->answer('sendMessage', FakeBotApi::error(400, 'Bad Request: chat not found'));
    SupportFlow::run($this, $this->updates, $this->updates->text());

    expect(SupportOperator::query()->findOrFail(601)->chat_state->value)->toBe('blocked');
    $this->api->assertSent('copyMessage', ['chat_id' => 602]);
    Event::assertNotDispatched(ChatUnreachable::class);
});

it('records an unauthorized support send against the support breaker', function (): void {
    config(['telegram.pacing.breaker_threshold' => 1]);
    $this->api->answer('sendMessage', FakeBotApi::unauthorized());
    expect(fn () => app(SupportSender::class)->message('test', 601, 'example'))->toThrow(Unauthorized::class);
    $pacer = app(TelegramPacer::class);
    expect($pacer->forBot(TelegramBotKey::Support)->blocked()?->cause)->toBe('breaker')
        ->and($pacer->blocked())->toBeNull();
    expect(fn () => app(SupportSender::class)->message('next', 602, 'example'))->toThrow(SendDeferred::class);
});

it('refuses to retarget a paced Telegram client', function (): void {
    $paced = TelegramBot::fromConfig()->client()->forPacedSend(static function (): void {});
    expect(fn () => $paced->forBot(TelegramBotKey::Support))->toThrow(LogicException::class);
});

it('answers unsupported messages and reports when no operator is reachable', function (): void {
    Log::spy();
    config(['telegram.support.operator_ids' => []]);
    SupportFlow::run($this, $this->updates, $this->updates->contact());
    $this->travel(2)->seconds();
    SupportFlow::run($this, $this->updates, $this->updates->text());
    $this->api->assertSent('sendMessage', ['text' => BotText::get('support.unsupported')]);
    $this->api->assertSent('sendMessage', ['text' => BotText::get('support.unavailable')]);
    Log::shouldHaveReceived('error')->once()->with('support.no_operator', ['thread_id' => SupportThread::query()->sole()->id]);
});

it('reads send records identically on a cache store that returns strings for numbers', function (): void {
    $sender = app(SupportSender::class);
    $legacySentKey = 'support:send:'.hash('sha256', 'legacy-sent:601');
    $legacyAmbiguousKey = 'support:send:'.hash('sha256', 'legacy-ambig:601');

    StringNumbersArrayStore::install();
    $first = $sender->message('step-msg', 601, 'Hello');
    expect($first)->toBeInt()->toBeGreaterThan(0)
        ->and($sender->message('step-msg', 601, 'Hello'))->toBe($first)
        ->and(count($this->api->calls()))->toBe(1);

    $this->travel(2)->seconds();
    $this->api->answer('copyMessage', FakeBotApi::connectionFailure());
    expect($sender->copy('step-ambig', 601, UpdateFactory::FIRST_USER_ID, 42))->toBeNull()
        ->and($sender->copy('step-ambig', 601, UpdateFactory::FIRST_USER_ID, 42))->toBeNull()
        ->and(count($this->api->calls()))->toBe(2);

    Cache::put($legacySentKey, 4242, 3600);
    Cache::put($legacyAmbiguousKey, 0, 3600);

    expect(Cache::get($legacySentKey))->toBe('4242')
        ->and(Cache::get($legacyAmbiguousKey))->toBe('0')
        ->and($sender->message('legacy-sent', 601, 'Hello'))->toBe(4242)
        ->and($sender->message('legacy-ambig', 601, 'Hello'))->toBeNull()
        ->and(count($this->api->calls()))->toBe(2);

    config(['cache.default' => 'array']);
    Cache::put($legacySentKey, 4242, 3600);
    Cache::put($legacyAmbiguousKey, 0, 3600);
    expect($sender->message('legacy-sent', 601, 'Hello'))->toBe(4242)
        ->and($sender->message('legacy-ambig', 601, 'Hello'))->toBeNull()
        ->and(count($this->api->calls()))->toBe(2);
});

it('ignores left and kicked group membership updates and never feeds the breaker on leaveChat 4xx', function (): void {
    config(['telegram.pacing.breaker_threshold' => 1]);
    $group = (new UpdateFactory(600_000_001))->inGroup();

    SupportFlow::run($this, $group, $group->myChatMember('left'));
    SupportFlow::run($this, $group, $group->myChatMember('kicked'));
    $this->api->assertNothingSent();

    $this->api->answer('leaveChat', FakeBotApi::error(403, 'Forbidden: bot is not a member of the supergroup chat'));
    $update = $group->myChatMember('member');
    SupportFlow::run($this, $group, $update);

    $pacer = app(TelegramPacer::class)->forBot(TelegramBotKey::Support);
    expect($this->api->methods())->toBe(['leaveChat'])
        ->and(TelegramUpdate::query()->where('update_id', $update['update_id'])->sole()->status)->toBe(TelegramUpdateStatus::Done)
        ->and($pacer->blocked())->toBeNull()
        ->and(app(BotMetrics::class)->read('support_breaker_open_total'))->toBe([]);
});

it('leaves the next breaker probe available after leaveChat is refused', function (): void {
    config(['telegram.pacing.breaker_threshold' => 1, 'telegram.pacing.breaker_open_seconds' => 5]);
    $pacer = app(TelegramPacer::class)->forBot(TelegramBotKey::Support);
    $pacer->recordFailure();
    $this->travel(6)->seconds();
    $group = (new UpdateFactory(600_000_001))->inGroup();
    $this->api->answer('leaveChat', FakeBotApi::error(403, 'Forbidden: bot is not a member of the supergroup chat'));

    SupportFlow::run($this, $group, $group->myChatMember('member'));

    expect($this->api->methods())->toBe(['leaveChat'])
        ->and($pacer->blocked())->toBeNull()
        ->and($pacer->reserve(601)->probe)->not->toBeNull();
});

it('defers a flood-limited leaveChat and pauses support sends without feeding the breaker', function (): void {
    $this->freezeTime();
    config(['telegram.pacing.breaker_threshold' => 1]);
    $group = $this->updates->inGroup();
    $update = $group->myChatMember('member');
    $group->postSupport($update)->assertOk();
    $this->api->answer('leaveChat', FakeBotApi::tooManyRequests(17));
    $job = new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, $update['update_id']);
    $job->withFakeQueueInteractions();

    app()->call([$job, 'handle']);

    $pacer = app(TelegramPacer::class);
    $support = $pacer->forBot(TelegramBotKey::Support);
    expect($support->blocked()?->cause)->toBe('retry_after')
        ->and($support->blocked()?->retryIn)->toBe(17)
        ->and($pacer->blocked())->toBeNull()
        ->and(app(BotMetrics::class)->read('support_breaker_open_total'))->toBe([])
        ->and(TelegramUpdate::query()->sole()->status)->toBe(TelegramUpdateStatus::Received);
    $job->assertReleased(17);

    $this->travel(17)->seconds();
    expect($support->blocked())->toBeNull();
    $job->withFakeQueueInteractions();
    app()->call([$job, 'handle']);

    $job->assertNotReleased();
    expect($this->api->methods())->toBe(['leaveChat', 'leaveChat'])
        ->and(TelegramUpdate::query()->sole()->status)->toBe(TelegramUpdateStatus::Done);
});

it('fails an unauthorized leaveChat update without feeding the breaker', function (): void {
    config(['telegram.pacing.breaker_threshold' => 1]);
    $group = $this->updates->inGroup();
    $update = $group->myChatMember('member');
    $group->postSupport($update)->assertOk();
    $this->api->answer('leaveChat', FakeBotApi::unauthorized());
    $job = new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, $update['update_id']);
    $job->withFakeQueueInteractions();

    expect(function () use ($job): void {
        try {
            app()->call([$job, 'handle']);
        } catch (UpdateProcessingFailed $failure) {
            $job->failed($failure);

            throw $failure;
        }
    })->toThrow(UpdateProcessingFailed::class, Unauthorized::class);

    $job->assertNotReleased();
    expect($this->api->methods())->toBe(['leaveChat'])
        ->and(TelegramUpdate::query()->sole()->status)->toBe(TelegramUpdateStatus::Failed)
        ->and(app(BotMetrics::class)->read('support_updates_processed_total'))->toBe(['result=failed,type=my_chat_member' => 1])
        ->and(app(BotMetrics::class)->read('support_breaker_open_total'))->toBe([])
        ->and(app(TelegramPacer::class)->forBot(TelegramBotKey::Support)->blocked())->toBeNull();
});

it('leaves pacer counters unchanged when the send record refuses a send', function (): void {
    $this->freezeTime();
    config(['telegram.pacing.global_per_second' => 2]);
    $key = 'support:send:'.hash('sha256', 'refused-step:601');
    Cache::put($key, 'contended', 3600);
    $pacer = app(TelegramPacer::class)->forBot(TelegramBotKey::Support);
    $globalKey = 'tg:pace:global:'.UpdateFactory::SUPPORT_BOT_ID;
    $userKey = 'tg:pace:user:'.UpdateFactory::SUPPORT_BOT_ID.':601';
    expect($pacer->reserve(602)->allowed)->toBeTrue();
    $before = Cache::get($globalKey);

    expect(fn () => app(SupportSender::class)->message('refused-step', 601, 'Hello'))->toThrow(SendDeferred::class);

    $this->api->assertNothingSent();
    expect(Cache::get($globalKey))->toBe($before)
        ->and(Cache::get($userKey))->toBeNull()
        ->and(Cache::get($key))->toBe('contended')
        ->and(app(BotMetrics::class)->read('support_send_deferred_total'))->toBe([])
        ->and($pacer->reserve(601)->allowed)->toBeTrue();
});

it('logs info without unavailable or no_operator when every copy returns BadRequest, and sends unavailable without no_operator when every send fails', function (): void {
    Log::spy();
    config(['telegram.support.operator_ids' => [601, 602]]);

    // Pre-seed recent relays so headers are skipped and copies run immediately.
    $thread = SupportThread::factory()->create(['telegram_chat_id' => UpdateFactory::FIRST_USER_ID]);
    SupportRelay::factory()->create(['thread_id' => $thread->id, 'operator_chat_id' => 601, 'created_at' => now()]);
    SupportRelay::factory()->create(['thread_id' => $thread->id, 'operator_chat_id' => 602, 'created_at' => now()]);

    $this->api->answer(
        'copyMessage',
        FakeBotApi::error(400, 'Bad Request: message to copy not found'),
        FakeBotApi::error(400, 'Bad Request: message to copy not found'),
    );
    SupportFlow::run($this, $this->updates, $this->updates->text());

    $this->api->assertNotSent('sendMessage');
    expect($this->api->methods())->toBe(['copyMessage', 'copyMessage']);
    Log::shouldNotHaveReceived('error');
    Log::shouldHaveReceived('info')->with('support.copy_refused', ['thread_id' => $thread->id])->once();

    $this->travel(2)->seconds();
    $this->api->answer('copyMessage', FakeBotApi::serverError(), FakeBotApi::serverError());
    SupportFlow::run($this, $this->updates, $this->updates->text());

    $this->api->assertSent('sendMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'text' => BotText::get('support.unavailable')]);
    Log::shouldNotHaveReceived('error');

    $this->travel(2)->seconds();
    $this->api->answer('copyMessage', FakeBotApi::blocked(), FakeBotApi::blocked());
    SupportFlow::run($this, $this->updates, $this->updates->text());

    expect(SupportOperator::query()->findOrFail(601)->chat_state)->toBe(ChatState::Blocked)
        ->and(SupportOperator::query()->findOrFail(602)->chat_state)->toBe(ChatState::Blocked);
    Log::shouldHaveReceived('error')->with('support.no_operator', ['thread_id' => $thread->id])->once();
});

it('reports unavailable when a rejected copy is mixed with an unreachable operator or the headers are rejected', function (bool $header, bool $unreachable): void {
    Log::spy();
    $refused = FakeBotApi::error(400, 'Bad Request: message refused');

    if ($header) {
        $this->freezeTime();
        $pacer = app(TelegramPacer::class)->forBot(TelegramBotKey::Support);
        expect($pacer->reserve(UpdateFactory::FIRST_USER_ID)->allowed)->toBeTrue();
        $this->api->answer('sendMessage', $refused, $refused);
        if ($unreachable) {
            config(['telegram.support.operator_ids' => [601, 602, 603]]);
            $this->api->answer('sendMessage', FakeBotApi::blocked());
        }
    } else {
        $this->api->answer('copyMessage', $refused, FakeBotApi::blocked());
    }

    SupportFlow::run($this, $this->updates, $this->updates->text());

    $this->api->assertSent('sendMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'text' => BotText::get('support.unavailable')]);
    $context = ['thread_id' => SupportThread::query()->sole()->id];
    Log::shouldNotHaveReceived('info', ['support.copy_refused', $context]);

    if ($header) {
        $this->api->assertNotSent('copyMessage');
        Log::shouldHaveReceived('error')->with('support.header_refused', $context)->once();
        Log::shouldNotHaveReceived('error', ['support.no_operator', $context]);
    } else {
        Log::shouldNotHaveReceived('error');
    }
})->with(['header' => [true, false], 'header with unreachable operator' => [true, true], 'mixed' => [false, true]]);

it('marks an operator blocked when unreachable and clears it on the next successful send', function (): void {
    config(['telegram.support.operator_ids' => [601]]);
    $this->api->answer('sendMessage', FakeBotApi::blocked());
    SupportFlow::run($this, $this->updates, $this->updates->text());

    expect(SupportOperator::query()->findOrFail(601)->chat_state)->toBe(ChatState::Blocked);

    $this->travel(2)->seconds();
    $this->updates->fromUser(601);
    SupportFlow::run($this, $this->updates, $this->updates->command('/start'));

    expect(SupportOperator::query()->findOrFail(601)->chat_state)->toBe(ChatState::Active);

    // A successful send clears a blocked state even without a prior incoming operator message (e.g. failed() reply).
    SupportOperator::query()->whereKey(601)->update(['chat_state' => ChatState::Blocked->value]);
    $this->travel(2)->seconds();
    $this->updates->fromUser(601);
    $failUpdate = $this->updates->text();
    $this->updates->postSupport($failUpdate)->assertOk();
    (new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, $failUpdate['update_id']))->failed(new RuntimeException('failed'));

    expect(SupportOperator::query()->findOrFail(601)->chat_state)->toBe(ChatState::Active);
});

it('relays document, voice and video messages with closed action-log kinds', function (): void {
    ActionLogTestDatabase::ignoreTestTransaction();
    config(['telegram.support.operator_ids' => [601]]);
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);

    SupportFlow::run($this, $this->updates, $this->updates->content(['document' => ['file_id' => 'doc-1', 'file_name' => 'a.pdf']]));
    $this->travel(2)->seconds();
    SupportFlow::run($this, $this->updates, $this->updates->voice());
    $this->travel(2)->seconds();
    SupportFlow::run($this, $this->updates, $this->updates->content(['video' => ['file_id' => 'vid-1']]));

    expect(array_count_values($this->api->methods())['copyMessage'])->toBe(3)
        ->and(collect($this->api->calls())->where('1.text', BotText::get('support.unsupported'))->count())->toBe(0);

    $messages = ActionLogEntry::query()->where('user_id', $user->id)->where('name', 'bot_support_message')->orderBy('id')->get();
    expect($messages->pluck('props')->all())->toBe([['kind' => 'document'], ['kind' => 'voice'], ['kind' => 'other']])
        ->and($messages->pluck('channel')->unique()->values()->all())->toBe([ActionChannel::Bot->value]);
});

it('formats operator headers for guests and linked HOMI users with locale and listing without personal names', function (): void {
    config(['telegram.support.operator_ids' => [601]]);

    $guestUpdates = (new UpdateFactory(610_000_001))->fromUser(710, 'en-GB', 'secret_guest_handle');
    SupportFlow::run($this, $guestUpdates, $guestUpdates->text());
    $guestThread = SupportThread::query()->where('telegram_chat_id', 710)->sole();

    $expectedGuestHeader = BotText::get('support.operator.header', [
        'number' => $guestThread->id,
        'locale' => 'en',
        'who' => BotText::plain('support.operator.guest', locale: 'ru'),
        'listing' => '',
    ], 'ru');
    $this->api->assertSent('sendMessage', ['chat_id' => 601, 'text' => $expectedGuestHeader, 'parse_mode' => 'HTML']);

    $this->travel(2)->seconds();
    $user = User::factory()->telegram()->create(['telegram_user_id' => 711]);
    UserSetting::factory()->for($user)->create(['locale' => Locale::Uz]);
    $linkedUpdates = (new UpdateFactory(620_000_001))->fromUser(711, 'ru', 'secret_homi_handle');
    SupportFlow::run($this, $linkedUpdates, $linkedUpdates->command('/start', 'l_91234'));
    $this->travel(2)->seconds();
    SupportFlow::run($this, $linkedUpdates, $linkedUpdates->text());
    $linkedThread = SupportThread::query()->where('telegram_chat_id', 711)->sole();

    $expectedUserHeader = BotText::get('support.operator.header', [
        'number' => $linkedThread->id,
        'locale' => 'uz',
        'who' => BotText::plain('support.operator.user', ['id' => $user->id], 'ru'),
        'listing' => BotText::plain('support.operator.listing', ['listing_number' => 91234], 'ru'),
    ], 'ru');
    $this->api->assertSent('sendMessage', ['chat_id' => 601, 'text' => $expectedUserHeader, 'parse_mode' => 'HTML']);
    expect($expectedGuestHeader.$expectedUserHeader)->not->toContain('secret_guest_handle')
        ->and($expectedGuestHeader.$expectedUserHeader)->not->toContain('secret_homi_handle')
        ->and($expectedGuestHeader.$expectedUserHeader)->not->toContain('Synthetic');
});

it('relays a user close command as ordinary text without closing the thread or logging a staff action', function (): void {
    Log::spy();
    config(['telegram.support.operator_ids' => [601]]);

    SupportFlow::run($this, $this->updates, $this->updates->command('/close'));
    $thread = SupportThread::query()->sole();

    expect($thread->status->value)->toBe('open');
    $this->api->assertSent('copyMessage', ['chat_id' => 601, 'from_chat_id' => UpdateFactory::FIRST_USER_ID]);
    expect(collect($this->api->calls())->where('1.text', BotText::get('support.operator.closed', ['number' => $thread->id]))->count())->toBe(0);
    Log::shouldNotHaveReceived('info');
});

it('keeps every Bot API call outside any new database transaction', function (): void {
    config(['telegram.support.operator_ids' => [601]]);
    $baseline = DB::transactionLevel();
    $levels = [];

    foreach (['sendMessage', 'copyMessage', 'leaveChat'] as $method) {
        $this->api->during($method, static function () use (&$levels, $baseline): void {
            $levels[] = DB::transactionLevel() - $baseline;
        });
    }

    SupportFlow::run($this, $this->updates, $this->updates->text());
    $this->travel(2)->seconds();
    SupportFlow::run($this, $this->updates->fromUser(601), SupportFlow::reply($this->updates->text(), 601));
    $group = (new UpdateFactory(600_000_001))->inGroup();
    SupportFlow::run($this, $group, $group->myChatMember('member'));

    expect($levels)->not->toBeEmpty()
        ->and(array_unique($levels))->toBe([0]);
});

it('records each completed relay before the next copy and stops fan-out when the thread disappears', function (string $second): void {
    $thread = SupportThread::factory()->create(['telegram_chat_id' => UpdateFactory::FIRST_USER_ID]);
    $copies = [];
    $this->api->during('copyMessage', static function (array $params) use ($thread, &$copies): void {
        $copies[] = $params['chat_id'];

        if ($params['chat_id'] === 602) {
            expect(SupportRelay::query()->where('thread_id', $thread->id)->where('purpose', 'message')->sole()->operator_chat_id)->toBe(601);
            $thread->delete();
        }
    });

    config(['telegram.support.operator_ids' => [601, 602, 603]]);
    foreach ([601, 602, 603] as $chat) {
        SupportRelay::factory()->create(['thread_id' => $thread->id, 'operator_chat_id' => $chat]);
    }
    $failure = match ($second) {
        'ambiguous' => FakeBotApi::connectionFailure(),
        'unreachable' => FakeBotApi::blocked(),
        'refused' => FakeBotApi::error(400, 'Bad Request: message to copy not found'),
        default => null,
    };
    if ($failure !== null) {
        $this->api->answer('copyMessage', FakeBotApi::ok(['message_id' => 9101]), $failure);
    }

    $update = $this->updates->text();
    SupportFlow::run($this, $this->updates, $update);

    expect($copies)->toBe([601, 602])
        ->and($thread->fresh())->toBeNull()
        ->and(SupportRelay::query()->count())->toBe(0)
        ->and(TelegramUpdate::query()->where('update_id', $update['update_id'])->sole()->status)->toBe(TelegramUpdateStatus::Done);
    $this->api->assertNotSent('sendMessage');
})->with(['confirmed' => 'confirmed', 'ambiguous' => 'ambiguous', 'unreachable' => 'unreachable', 'refused' => 'refused']);
