<?php

use App\Enums\Locale;
use App\Enums\Telegram\TelegramBotKey;
use App\Events\Telegram\ChatUnreachable;
use App\Exceptions\Delivery\SendDeferred;
use App\Models\SupportOperator;
use App\Models\SupportRelay;
use App\Models\SupportThread;
use App\Models\User;
use App\Models\UserSetting;
use App\Services\Delivery\SupportSender;
use App\Services\Delivery\TelegramPacer;
use App\Telegram\Client\Exceptions\Unauthorized;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Rendering\BotText;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Telegram\FakeBotApi;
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

    $this->travel(2)->seconds();
    SupportFlow::run($this, $this->updates->fromUser(701), $this->updates->command('/start', 'l_abc'));
    expect(SupportThread::query()->where('telegram_chat_id', 701)->sole()->listing_number)->toBeNull();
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
