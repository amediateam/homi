<?php

use App\Enums\Analytics\ActionChannel;
use App\Enums\Support\ChatState;
use App\Enums\Support\ThreadStatus;
use App\Enums\TelegramUpdateStatus;
use App\Events\Telegram\ChatUnreachable;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\ActionLogEntry;
use App\Models\SupportOperator;
use App\Models\SupportRelay;
use App\Models\SupportThread;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Telegram\Client\Exceptions\Unauthorized;
use App\Telegram\Rendering\BotText;
use App\Telegram\Support\SupportRelayService;
use App\Telegram\Updates\UpdateProcessingFailed;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Arr;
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
    SupportFlow::run($this, $this->updates, $this->updates->text());
    $this->travel(2)->seconds();
});

it('delivers an answer and routes further replies to the copies made for other operators', function (): void {
    $thread = SupportThread::query()->sole();
    $this->updates->fromUser(601);
    SupportFlow::run($this, $this->updates, SupportFlow::reply($this->updates->text(), 601));
    $this->api->assertSent('copyMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'from_chat_id' => 601]);
    $this->api->assertSent('sendMessage', [
        'chat_id' => 602,
        'text' => BotText::get('support.operator.answered', ['number' => $thread->id], 'ru'),
        'parse_mode' => 'HTML',
    ]);
    $this->api->assertSent('copyMessage', ['chat_id' => 602, 'from_chat_id' => 601]);
    expect(SupportRelay::query()->count())->toBe(6);

    $this->travel(2)->seconds();
    $this->updates->fromUser(602);
    SupportFlow::run($this, $this->updates, SupportFlow::reply($this->updates->text(), 602));
    $this->api->assertSent('copyMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'from_chat_id' => 602]);
});

it('retries a deferred answer echo on a string-returning cache store without duplicating the user copy or failing', function (): void {
    StringNumbersArrayStore::install();
    $this->api->answer('copyMessage', FakeBotApi::ok(['message_id' => 9101]), FakeBotApi::tooManyRequests(1));
    $this->updates->fromUser(601);
    $reply = SupportFlow::reply($this->updates->text(), 601);
    SupportFlow::run($this, $this->updates, $reply);

    $row = TelegramUpdate::query()->where('update_id', $reply['update_id'])->sole();
    $userCopies = collect($this->api->calls())->filter(fn (array $call): bool => $call[0] === 'copyMessage' && $call[1]['chat_id'] === UpdateFactory::FIRST_USER_ID);
    $echoCopies = collect($this->api->calls())->filter(fn (array $call): bool => $call[0] === 'copyMessage' && $call[1]['chat_id'] === 602 && $call[1]['from_chat_id'] === 601);
    $operatorErrors = collect($this->api->calls())->filter(fn (array $call): bool => $call[0] === 'sendMessage' && $call[1]['chat_id'] === 601 && $call[1]['text'] === BotText::get('support.error'));

    expect($row->status)->toBe(TelegramUpdateStatus::Done)
        ->and($userCopies)->toHaveCount(1)
        ->and($echoCopies)->toHaveCount(2)
        ->and($operatorErrors)->toHaveCount(0)
        ->and(SupportRelay::query()->where('operator_chat_id', 602)->where('purpose', 'answer_echo')->count())->toBe(1);
});

it('duplicates only the correctly addressed answer when the array cache is lost before an echo retry', function (): void {
    $this->updates->fromUser(601);
    $answer = SupportFlow::reply($this->updates->text(), 601);
    $this->updates->postSupport($answer)->assertOk();
    $job = new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, $answer['update_id']);
    $job->withFakeQueueInteractions();
    app()->call([$job, 'handle']);
    $job->assertReleased(1);

    Cache::store('array')->flush();
    $this->travel(2)->seconds();
    $job->withFakeQueueInteractions();
    app()->call([$job, 'handle']);
    $job->assertNotReleased();

    $row = TelegramUpdate::query()->where('update_id', $answer['update_id'])->sole();
    $copies = collect($this->api->calls())->where('0', 'copyMessage')->where('1.from_chat_id', 601);
    expect($row->status)->toBe(TelegramUpdateStatus::Done)
        ->and($copies->pluck('1.chat_id')->all())->toBe([UpdateFactory::FIRST_USER_ID, UpdateFactory::FIRST_USER_ID, 602])
        ->and(SupportRelay::query()->where('source_update_id', $row->id)->orderBy('id')->pluck('purpose')->all())->toBe(['answer_notice', 'answer_echo']);
    expect(collect($this->api->calls())->where('0', 'sendMessage')->where('1.chat_id', 602)
        ->where('1.text', BotText::get('support.operator.answered', ['number' => SupportThread::query()->sole()->id], 'ru'))->count())->toBe(1);
});

it('accepts staff commands only as replies in an authorized chat, logs them and stops blocked user messages', function (): void {
    $staffLogs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$staffLogs): void {
        if ($event->message === 'support.staff_action') {
            $staffLogs[] = ['level' => $event->level, 'context' => Arr::except($event->context, ['request_id'])];
        }
    });
    $this->updates->fromUser(601);
    SupportFlow::run($this, $this->updates, $this->updates->text());
    $this->api->assertSent('sendMessage', ['chat_id' => 601, 'text' => BotText::get('support.operator.hint')]);

    foreach (['/who' => 'open', '/close' => 'closed', '/block' => 'blocked', '/unblock' => 'open'] as $command => $status) {
        $this->travel(2)->seconds();
        SupportFlow::run($this, $this->updates, SupportFlow::reply($this->updates->command($command), 601));
        $thread = SupportThread::query()->sole();
        expect($thread->status->value)->toBe($status);
        $expected = match ($command) {
            '/who' => app(SupportRelayService::class)->header($thread),
            '/close' => BotText::get('support.operator.closed', ['number' => $thread->id]),
            '/block' => BotText::get('support.operator.blocked', ['number' => $thread->id]),
            '/unblock' => BotText::get('support.operator.unblocked', ['number' => $thread->id]),
        };
        expect(array_last($this->api->calls()))->toBe(['sendMessage', [
            'chat_id' => 601, 'text' => $expected, 'parse_mode' => 'HTML',
        ]]);

        if ($command === '/block') {
            $copiesBefore = collect($this->api->calls())->where('0', 'copyMessage')->count();
            $relaysBefore = SupportRelay::query()->count();

            $this->updates->fromUser();
            SupportFlow::run($this, $this->updates, $this->updates->text());
            $this->travel(2)->seconds();
            SupportFlow::run($this, $this->updates, $this->updates->text());

            expect(collect($this->api->calls())->where('1.text', BotText::get('support.blocked'))->count())->toBe(1)
                ->and(collect($this->api->calls())->where('0', 'copyMessage')->count())->toBe($copiesBefore)
                ->and(SupportRelay::query()->count())->toBe($relaysBefore);

            $this->travel(24)->hours();
            $this->travel(1)->second();
            SupportFlow::run($this, $this->updates, $this->updates->text());

            expect(collect($this->api->calls())->where('1.text', BotText::get('support.blocked'))->count())->toBe(2)
                ->and(collect($this->api->calls())->where('0', 'copyMessage')->count())->toBe($copiesBefore)
                ->and(SupportRelay::query()->count())->toBe($relaysBefore);

            $this->updates->fromUser(601);
        }
    }

    $thread = SupportThread::query()->where('telegram_chat_id', UpdateFactory::FIRST_USER_ID)->sole();
    expect($staffLogs)->toBe([
        ['level' => 'info', 'context' => ['action' => 'close', 'thread_id' => $thread->id, 'operator' => 601]],
        ['level' => 'info', 'context' => ['action' => 'block', 'thread_id' => $thread->id, 'operator' => 601]],
        ['level' => 'info', 'context' => ['action' => 'unblock', 'thread_id' => $thread->id, 'operator' => 601]],
    ]);

    config(['telegram.support.operator_ids' => [602]]);
    $this->travel(2)->seconds();
    $formerReply = SupportFlow::reply($this->updates->text(), 601);
    SupportFlow::run($this, $this->updates, $formerReply);
    $thread = SupportThread::query()->where('telegram_chat_id', UpdateFactory::FIRST_USER_ID)->sole();
    $formerReplyRow = TelegramUpdate::query()->where('update_id', $formerReply['update_id'])->sole();

    expect($thread->status)->toBe(ThreadStatus::Open)
        ->and($thread->last_operator_message_at)->toBeNull()
        ->and(SupportRelay::query()->where('source_update_id', $formerReplyRow->id)->whereIn('purpose', ['answer_notice', 'answer_echo'])->exists())->toBeFalse()
        ->and(collect($this->api->calls())->filter(fn (array $call): bool => $call[0] === 'copyMessage' && $call[1]['chat_id'] === UpdateFactory::FIRST_USER_ID))->toHaveCount(0)
        ->and(collect($this->api->calls())->filter(fn (array $call): bool => $call[0] === 'sendMessage' && $call[1]['text'] === BotText::get('support.operator.answered', ['number' => $thread->id], 'ru')))->toHaveCount(0);

    $this->travel(2)->seconds();
    SupportFlow::run($this, $this->updates, SupportFlow::reply($this->updates->command('/block'), 601));
    expect($thread->fresh()?->status)->toBe(ThreadStatus::Open);
});

it('logs the committed staff action before attempting a reply that throws', function (string $action, ThreadStatus $status, bool $byNumber): void {
    $thread = SupportThread::query()->sole();
    if ($action === 'unblock') {
        $thread->update(['status' => ThreadStatus::Blocked, 'blocked_at' => now()]);
    }

    $this->updates->fromUser(601);
    $update = $byNumber
        ? $this->updates->command('/unblock', 't_'.$thread->id)
        : SupportFlow::reply($this->updates->command('/'.$action), 601);
    $this->updates->postSupport($update)->assertOk();
    $row = TelegramUpdate::query()->where('update_id', $update['update_id'])->sole();
    $baseline = DB::transactionLevel();
    $staffLogs = [];
    Event::listen(MessageLogged::class, static function (MessageLogged $event) use (&$staffLogs, $row, $thread): void {
        if ($event->message === 'support.staff_action') {
            $staffLogs[] = [
                $event->level, Arr::except($event->context, ['request_id']), $thread->fresh()?->status,
                DB::transactionLevel(), Cache::has("support:staff_done:{$row->id}"),
            ];
        }
    });
    $logsAtReply = null;
    $this->api->during('sendMessage', static function () use (&$logsAtReply, &$staffLogs): void {
        $logsAtReply = $staffLogs;
    });
    $this->api->answer('sendMessage', FakeBotApi::unauthorized());

    $job = new ProcessTelegramUpdateJob(UpdateFactory::SUPPORT_BOT_ID, $update['update_id']);
    expect(fn () => app()->call([$job, 'handle']))->toThrow(UpdateProcessingFailed::class, Unauthorized::class);

    $expected = [['info', ['action' => $action, 'thread_id' => $thread->id, 'operator' => 601], $status, $baseline, false]];
    expect($logsAtReply)->toBe($expected)
        ->and($staffLogs)->toBe($expected)
        ->and($thread->fresh()?->status)->toBe($status);
})->with([
    'close by reply' => ['close', ThreadStatus::Closed, false],
    'block by reply' => ['block', ThreadStatus::Blocked, false],
    'unblock by reply' => ['unblock', ThreadStatus::Open, false],
    'unblock by number' => ['unblock', ThreadStatus::Open, true],
]);

it('unblocks a full thread blocked for over 90 days with no relays left via /unblock t_<n>', function (): void {
    Log::spy();
    $thread = SupportThread::factory()->create([
        'telegram_chat_id' => 799,
        'status' => ThreadStatus::Blocked,
        'blocked_at' => now()->subDays(95),
        'last_user_message_at' => now()->subDays(95),
    ]);

    $this->updates->fromUser(601);
    SupportFlow::run($this, $this->updates, $this->updates->command('/unblock', 't_'.$thread->id));

    expect($thread->fresh())->not->toBeNull()
        ->and($thread->fresh()?->status)->toBe(ThreadStatus::Open)
        ->and($thread->fresh()?->blocked_at)->toBeNull();
    $this->api->assertSent('sendMessage', [
        'chat_id' => 601,
        'text' => BotText::get('support.operator.unblocked', ['number' => $thread->id]),
        'parse_mode' => 'HTML',
    ]);
    Log::shouldHaveReceived('info')->with('support.staff_action', [
        'action' => 'unblock',
        'thread_id' => $thread->id,
        'operator' => 601,
    ])->once();

    $this->travel(2)->seconds();
    $this->updates->fromUser(799);
    SupportFlow::run($this, $this->updates, $this->updates->text());
    $this->api->assertSent('copyMessage', ['chat_id' => 601, 'from_chat_id' => 799]);
});

it('marks an operator blocked if replying to them fails with ChatUnreachable', function (): void {
    $this->api->answer('sendMessage', FakeBotApi::blocked());
    $this->updates->fromUser(601);
    SupportFlow::run($this, $this->updates, $this->updates->command('/start'));

    expect(SupportOperator::query()->findOrFail(601)->chat_state)->toBe(ChatState::Blocked);
});

it('marks a user who blocked the support bot and tells the operator without a main-bot event', function (): void {
    Event::fake([ChatUnreachable::class]);
    $this->api->answer('copyMessage', FakeBotApi::blocked());
    $this->updates->fromUser(601);
    SupportFlow::run($this, $this->updates, SupportFlow::reply($this->updates->text(), 601));

    $this->api->assertSent('sendMessage', ['text' => BotText::get('support.operator.user_unreachable')]);
    expect(SupportThread::query()->sole()->chat_state->value)->toBe('blocked');
    Event::assertNotDispatched(ChatUnreachable::class);
});

it('records support events for the linked user after delivery, with only a closed message kind and none for staff actions', function (): void {
    ActionLogTestDatabase::ignoreTestTransaction();
    $user = User::factory()->telegram()->create(['telegram_user_id' => 703]);
    $this->travel(2)->seconds();
    $this->updates->fromUser(703);
    SupportFlow::run($this, $this->updates, $this->updates->photo());
    $this->travel(2)->seconds();

    $this->api->during('copyMessage', function (array $params): void {
        if ($params['chat_id'] === 703 && $params['from_chat_id'] === 601) {
            expect(ActionLogEntry::query()->where('name', 'bot_support_answered')->exists())->toBeFalse();
        }
    });
    $this->updates->fromUser(601);
    $reply = SupportFlow::reply($this->updates->content(['video' => ['file_id' => 'fake']]), 601);
    SupportFlow::run($this, $this->updates, $reply);

    $entries = ActionLogEntry::query()->orderBy('id')->get();
    expect($entries->pluck('name')->all())->toBe(['bot_support_opened', 'bot_support_message', 'bot_support_answered'])
        ->and($entries->pluck('props')->all())->toBe([['kind' => 'photo'], ['kind' => 'photo'], ['kind' => 'other']])
        ->and($entries->pluck('user_id')->unique()->values()->all())->toBe([$user->id])
        ->and($entries->pluck('channel')->unique()->values()->all())->toBe([ActionChannel::Bot->value]);

    $thread = SupportThread::query()->where('user_id', $user->id)->sole();
    foreach (['/close', '/block', '/unblock'] as $command) {
        $this->travel(2)->seconds();
        SupportFlow::run($this, $this->updates, SupportFlow::reply($this->updates->command($command), 601));
    }
    $this->travel(2)->seconds();
    SupportFlow::run($this, $this->updates, SupportFlow::reply($this->updates->command('/block'), 601));
    $this->travel(2)->seconds();
    SupportFlow::run($this, $this->updates, $this->updates->command('/unblock', 't_'.$thread->id));
    $this->travel(2)->seconds();
    SupportFlow::run($this, $this->updates, SupportFlow::reply($this->updates->command('/close'), 601));
    expect(ActionLogEntry::query()->count())->toBe(3);

    $this->updates->fromUser(703);
    SupportFlow::run($this, $this->updates, $this->updates->text());
    expect(SupportThread::query()->where('user_id', $user->id)->sole()->status->value)->toBe('open');
});
