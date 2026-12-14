<?php

use App\Enums\Analytics\ActionChannel;
use App\Events\Telegram\ChatUnreachable;
use App\Models\ActionLogEntry;
use App\Models\SupportRelay;
use App\Models\SupportThread;
use App\Models\User;
use App\Telegram\Rendering\BotText;
use App\Telegram\Support\SupportRelayService;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Bot\ActionLogTestDatabase;
use Tests\Support\Telegram\FakeBotApi;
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
    $this->updates->fromUser(601);
    SupportFlow::run($this, $this->updates, SupportFlow::reply($this->updates->text(), 601));
    $this->api->assertSent('copyMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'from_chat_id' => 601]);
    $this->api->assertSent('copyMessage', ['chat_id' => 602, 'from_chat_id' => 601]);
    expect(SupportRelay::query()->count())->toBe(6);

    $this->travel(2)->seconds();
    $this->updates->fromUser(602);
    SupportFlow::run($this, $this->updates, SupportFlow::reply($this->updates->text(), 602));
    $this->api->assertSent('copyMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'from_chat_id' => 602]);
});

it('accepts staff commands only as replies in an authorized chat', function (): void {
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
            $this->updates->fromUser();
            SupportFlow::run($this, $this->updates, $this->updates->text());
            $this->travel(2)->seconds();
            SupportFlow::run($this, $this->updates, $this->updates->text());
            expect(collect($this->api->calls())->where('1.text', BotText::get('support.blocked'))->count())->toBe(1);
            $this->updates->fromUser(601);
        }
    }

    config(['telegram.support.operator_ids' => []]);
    $this->travel(2)->seconds();
    SupportFlow::run($this, $this->updates, SupportFlow::reply($this->updates->command('/block'), 601));
    expect(SupportThread::query()->where('telegram_chat_id', UpdateFactory::FIRST_USER_ID)->sole()->status->value)->toBe('open');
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

it('records support events for the linked user after delivery, with only a closed message kind', function (): void {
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

    $this->travel(2)->seconds();
    SupportFlow::run($this, $this->updates, SupportFlow::reply($this->updates->command('/close'), 601));
    expect(ActionLogEntry::query()->count())->toBe(3);
    $this->updates->fromUser(703);
    SupportFlow::run($this, $this->updates, $this->updates->text());
    expect(SupportThread::query()->where('user_id', $user->id)->sole()->status->value)->toBe('open');
});
