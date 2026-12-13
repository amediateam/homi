<?php

use App\Enums\Access\AccessGrantState;
use App\Enums\Telegram\ConversationKind;
use App\Enums\Telegram\UpdateKind;
use App\Enums\TelegramUpdateStatus;
use App\Events\Telegram\ChatUnreachable;
use App\Jobs\Telegram\ProcessTelegramUpdateJob;
use App\Models\AccessGrant;
use App\Models\ActionLogEntry;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Identity\UserResolver;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Conversations\RadarWizard\TypedAmountInput;
use App\Telegram\Conversations\RadarWizard\Wizard;
use App\Telegram\Handlers\AppCommand;
use App\Telegram\Handlers\ChatMemberHandler;
use App\Telegram\Handlers\CommandFallback;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Handlers\Contracts\MessageHandler;
use App\Telegram\Handlers\Contracts\NonPrivateHandler;
use App\Telegram\Handlers\FirstRadarTip;
use App\Telegram\Handlers\FoundPoll;
use App\Telegram\Handlers\FreeTextQuery;
use App\Telegram\Handlers\GroupChatHandler;
use App\Telegram\Handlers\HelpCommand;
use App\Telegram\Handlers\LanguageCallback;
use App\Telegram\Handlers\NewRadarCommand;
use App\Telegram\Handlers\NonTextMessageHandler;
use App\Telegram\Handlers\PingCommand;
use App\Telegram\Handlers\StartCommand;
use App\Telegram\Handlers\SubsCommand;
use App\Telegram\Handlers\VoiceQuery;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\EditMessage;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\HandlerRegistry;
use App\Telegram\Updates\IncomingUpdate;
use App\Telegram\Updates\UpdateProcessingFailed;
use App\Telegram\Updates\UpdateProcessor;
use App\Telegram\Updates\UpdateRouter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Tests\Support\Bot\ActionLogTestDatabase;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-51, "Pest feature — UpdateRouterTest" (KV-TG-001, SEC-REQ-010, SEC-REQ-011, DEC-51): the router behind WP-50's
 * ledger job, with handlers defined here. Updates are posted to the webhook with the queue faked and their job is run
 * as a worker runs it. Callbacks are decoded and dispatched (rows 3–5); the replies the handlers return are run by the
 * responder. Outdated buttons are `StaleCallbackTest`.
 */

const ROUTER_BOT_ID = 123456789;

/** What the test handlers saw, in order: [handler, payload or kind]. */
final class RouterProbe
{
    /** @var list<array{0: string, 1: string}> */
    public static array $calls = [];

    public static int $failures = 0;
}

final class RouterStartHandler implements CommandHandler
{
    public function handle(BotContext $ctx, string $payload): array
    {
        if (RouterProbe::$failures > 0) {
            RouterProbe::$failures--;

            throw new RuntimeException('The synthetic handler failed for Synthetic private words.');
        }

        RouterProbe::$calls[] = ['start', $payload];
        $ctx->bot->sendMessage(['chat_id' => $ctx->chatId, 'text' => 'started']);

        return [];
    }
}

final class RouterRadarCommand implements CommandHandler
{
    public function handle(BotContext $ctx, string $payload): array
    {
        RouterProbe::$calls[] = ['new', $payload];

        return [];
    }
}

final class RouterTextHandler implements MessageHandler
{
    public function handle(BotContext $ctx, IncomingUpdate $update): array
    {
        RouterProbe::$calls[] = ['text', $update->kind()->value];

        return [];
    }
}

final class RouterVoiceHandler implements MessageHandler
{
    public function handle(BotContext $ctx, IncomingUpdate $update): array
    {
        RouterProbe::$calls[] = ['voice', $update->kind()->value];

        return [];
    }
}

final class RouterFallbackHandler implements MessageHandler
{
    public function handle(BotContext $ctx, IncomingUpdate $update): array
    {
        RouterProbe::$calls[] = ['fallback', $update->kind()->value];

        return [new SendMessage('fallback <reply>')];
    }
}

final class RouterAmountInput implements MessageHandler
{
    public function handle(BotContext $ctx, IncomingUpdate $update): array
    {
        RouterProbe::$calls[] = ['amount', $update->kind()->value];

        return [];
    }
}

/** A card button: accepts `k1:cd:<number>:fv:<0 or 1>`; answers with a toast unless the number is `0`. */
final class RouterCardHandler implements CallbackHandler
{
    public function accepts(BotContext $ctx, CallbackPayload $p): bool
    {
        return count($p->args) === 3 && $p->args[1] === 'fv' && in_array($p->args[2], ['0', '1'], true);
    }

    public function handle(BotContext $ctx, CallbackPayload $p): array
    {
        RouterProbe::$calls[] = ['cd', implode(':', $p->args)];

        return $p->args[0] === '0' ? [] : [new EditMessage('saved'), new Toast('Сохранил ✅')];
    }
}

final class RouterRejectingButton implements CallbackHandler
{
    public function accepts(BotContext $ctx, CallbackPayload $p): bool
    {
        RouterProbe::$calls[] = ['accepts', $p->args[0] ?? ''];

        return false;
    }

    public function handle(BotContext $ctx, CallbackPayload $p): array
    {
        RouterProbe::$calls[] = ['handled', ''];

        return [];
    }
}

/** A button whose replies are a toast, a new message and an edit, in that order. */
final class RouterRetriedButton implements CallbackHandler
{
    public function accepts(BotContext $ctx, CallbackPayload $p): bool
    {
        return true;
    }

    public function handle(BotContext $ctx, CallbackPayload $p): array
    {
        RouterProbe::$calls[] = ['rt', ''];

        return [new Toast('ok'), new SendMessage('new'), new EditMessage('edited')];
    }
}

final class RouterBeginningButton implements CallbackHandler
{
    public function accepts(BotContext $ctx, CallbackPayload $p): bool
    {
        return true;
    }

    public function handle(BotContext $ctx, CallbackPayload $p): array
    {
        $conversation = $ctx->conversation()->begin(ConversationKind::WizardNew, null, ['deal' => 'rent_long']);
        RouterProbe::$calls[] = ['bg', $conversation->sid];

        return [
            new Toast('ok'),
            (new SendMessage('start', InlineKeyboard::make()->callback('go', 'k1:go:'.$conversation->sid)))->forConversation($conversation),
            new EditMessage('edited'),
        ];
    }
}

final class RouterRadarButton implements CallbackHandler
{
    public function accepts(BotContext $ctx, CallbackPayload $p): bool
    {
        return true;
    }

    public function handle(BotContext $ctx, CallbackPayload $p): array
    {
        RouterProbe::$calls[] = ['nw', ''];

        return [];
    }
}

final class RouterNonPrivateHandler implements NonPrivateHandler
{
    public function handle(IncomingUpdate $update, TelegramBot $bot): void
    {
        RouterProbe::$calls[] = ['group', (string) $update->chatType()];
    }
}

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'brand.support_username' => 'homi_support_test']);
    Queue::fake();
    RouterProbe::$calls = [];
    RouterProbe::$failures = 0;
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
    $this->registry = new HandlerRegistry;
    app()->instance(HandlerRegistry::class, $this->registry);
    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event): void {
        $this->logged[] = [$event->level, $event->message, $event->context];
    });
});

/** Posts an update and runs its job once, as a worker would; the job's exception is returned, not thrown. */
function routeUpdate(array $update): ?Throwable
{
    (new UpdateFactory)->post($update)->assertOk();

    try {
        app()->call([new ProcessTelegramUpdateJob(ROUTER_BOT_ID, $update['update_id']), 'handle']);
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

function rerunUpdate(int $updateId): ?Throwable
{
    try {
        app()->call([new ProcessTelegramUpdateJob(ROUTER_BOT_ID, $updateId), 'handle']);
    } catch (Throwable $e) {
        return $e;
    }

    return null;
}

/** The conversation store of the first user, made as a first contact would make him. */
function firstUserConversation(): ConversationStore
{
    return ConversationStore::for(app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID, 'ru', false, false)->id);
}

/** @return list<array{0: string, 1: array<string, mixed>}> */
function answers(FakeBotApi $api): array
{
    return array_values(array_filter($api->calls(), fn (array $call): bool => $call[0] === 'answerCallbackQuery'));
}

it('is the update processor of the application, with the handlers of WP-52 registered and the wizard of WP-54 as the radar entries', function (): void {
    app()->forgetInstance(HandlerRegistry::class);
    $registry = app(HandlerRegistry::class);
    $plain = fn (string $class): array => ['class' => $class, 'radar' => false];
    $radar = fn (string $class): array => ['class' => $class, 'radar' => true];

    expect(app(UpdateProcessor::class))->toBeInstanceOf(UpdateRouter::class)
        ->and($registry)->toBe(app(HandlerRegistry::class))
        ->and($registry->commandFor('start'))->toBe($plain(StartCommand::class))
        ->and($registry->commandFor('app'))->toBe($plain(AppCommand::class))
        ->and($registry->commandFor('help'))->toBe($plain(HelpCommand::class))
        ->and($registry->commandFor('ping'))->toBe($plain(PingCommand::class))
        ->and($registry->commandFallbackFor())->toBe($plain(CommandFallback::class))
        ->and($registry->callbackFor('lg'))->toBe($plain(LanguageCallback::class))
        ->and($registry->callbackFor('nw'))->toBe($radar(NewRadarCommand::class))
        ->and($registry->callbackFor('wz'))->toBe($radar(Wizard::class))
        ->and($registry->callbackFor('tp'))->toBe($radar(FirstRadarTip::class))
        ->and($registry->callbackFor('sb'))->toBe($radar(SubsCommand::class))
        ->and($registry->commandFor('subs'))->toBe($radar(SubsCommand::class))
        ->and($registry->callbackFor('fp'))->toBe($plain(FoundPoll::class))
        ->and($registry->inputFor(ConversationKind::WizardNew, 'amount'))->toBe($radar(TypedAmountInput::class))
        ->and($registry->inputFor(ConversationKind::WizardEdit, 'amount'))->toBe($radar(TypedAmountInput::class))
        ->and($registry->messageFor(UpdateKind::ChatMember))->toBe($plain(ChatMemberHandler::class))
        ->and($registry->messageFallbackFor())->toBe($plain(NonTextMessageHandler::class))
        ->and($registry->nonPrivateClass())->toBe(GroupChatHandler::class)
        ->and($registry->commandFor('new'))->toBe($radar(NewRadarCommand::class))
        ->and($registry->messageFor(UpdateKind::Text))->toBe($radar(FreeTextQuery::class))
        ->and($registry->messageFor(UpdateKind::Voice))->toBe($radar(VoiceQuery::class));
});

it('makes a user without a name on /start and calls its handler once with the payload (case 1)', function (): void {
    $this->registry->command('start', RouterStartHandler::class);

    expect(routeUpdate($this->factory->command('/start', 's_web')))->toBeNull();

    $user = User::query()->sole();
    expect(RouterProbe::$calls)->toBe([['start', 's_web']])
        ->and($user->telegram_user_id)->toBe(UpdateFactory::FIRST_USER_ID)
        ->and($user->name)->toBeNull()
        ->and($this->api->methods())->toBe(['sendMessage']);
});

it('sends nothing and logs once, without the command, for a command with no handler and no fallback (case 3)', function (): void {
    $this->registry->command('start', RouterStartHandler::class);

    routeUpdate($this->factory->command('/secretcmd', 'private words'));

    $records = array_values(array_filter($this->logged, fn (array $record): bool => $record[1] === 'bot.command.unhandled'));
    expect($this->api->calls())->toBe([])
        ->and($records)->toHaveCount(1)
        ->and(array_values(array_diff(array_keys($records[0][2]), ['request_id'])))->toBe(['update_id', 'user_id'])
        ->and(json_encode($this->logged))->not->toContain('secretcmd');
});

it('answers a callback silently once when nothing answered it (case 4, part A)', function (): void {
    $update = $this->factory->callback('k1:cd:abc:fv:1');

    routeUpdate($update);

    expect($this->api->calls())->toBe([['answerCallbackQuery', ['callback_query_id' => $update['callback_query']['id']]]]);
});

it('makes no user and sends nothing for a group message, and hands it to the non-private handler (case 5)', function (): void {
    expect(routeUpdate($this->factory->inGroup()->command('/start')))->toBeNull()
        ->and(User::query()->count())->toBe(0)
        ->and($this->api->calls())->toBe([]);

    $this->registry->nonPrivate(RouterNonPrivateHandler::class);
    expect(routeUpdate($this->factory->inGroup()->text('hello')))->toBeNull()
        ->and(RouterProbe::$calls)->toBe([['group', 'supergroup']])
        ->and(TelegramUpdate::query()->pluck('status')->all())->each->toBe(TelegramUpdateStatus::Done)
        ->and(User::query()->count())->toBe(0)
        ->and($this->api->calls())->toBe([]);
});

it('answers a button pressed in a group silently while no non-private handler is registered', function (): void {
    $update = $this->factory->inGroup()->callback();

    expect(routeUpdate($update))->toBeNull()
        ->and(User::query()->count())->toBe(0)
        ->and($this->api->calls())->toBe([['answerCallbackQuery', ['callback_query_id' => $update['callback_query']['id']]]]);
});

it('makes no user for a membership update of an unknown user, and none for an inline button', function (): void {
    $inline = $this->factory->inlineCallback();

    expect(routeUpdate($this->factory->myChatMember('member')))->toBeNull()
        ->and(routeUpdate($inline))->toBeNull()
        ->and(TelegramUpdate::query()->pluck('status')->all())->toBe([TelegramUpdateStatus::Done, TelegramUpdateStatus::Done])
        ->and(User::query()->count())->toBe(0)
        ->and($this->api->calls())->toBe([['answerCallbackQuery', ['callback_query_id' => $inline['callback_query']['id']]]]);
});

it('gives a blocked user nothing but the silent answer of a button, also while access is paused (case 6)', function (): void {
    config(['access.paused' => true]);
    $this->registry->command('start', RouterStartHandler::class);
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    AccessGrant::query()->create(['user_id' => $user->id, 'state' => AccessGrantState::Blocked]);
    $callback = $this->factory->callback('k1:cd:abc:fv:1');

    routeUpdate($callback);
    routeUpdate($this->factory->command('/start'));

    expect(RouterProbe::$calls)->toBe([])
        ->and($this->api->calls())->toBe([['answerCallbackQuery', ['callback_query_id' => $callback['callback_query']['id']]]])
        ->and(AccessGrant::query()->count())->toBe(1);
});

it('drops the 31st callback of a minute with the slow-down toast and the 32nd with a silent answer (case 7)', function (): void {
    $this->factory->known();
    $this->freezeTime();
    $this->registry->command('start', RouterStartHandler::class)->callback('nw', RouterRadarButton::class);
    $updates = array_map(fn (): array => $this->factory->callback('k1:nw'), range(1, 32));

    foreach ($updates as $update) {
        routeUpdate($update);
    }

    $answers = answers($this->api);
    expect($answers)->toHaveCount(32)
        ->and(array_filter(array_slice($answers, 0, 30), fn (array $call): bool => isset($call[1]['text'])))->toBe([])
        ->and($answers[30][1])->toBe(['callback_query_id' => $updates[30]['callback_query']['id'], 'text' => 'Слишком много запросов — подождите минуту.'])
        ->and($answers[31][1])->toBe(['callback_query_id' => $updates[31]['callback_query']['id']])
        ->and($this->api->methods())->each->toBe('answerCallbackQuery');
});

it('drops the 31st command with one slow-down message in the user language, and later ones without any', function (): void {
    $this->freezeTime();
    $this->registry->command('start', RouterStartHandler::class);
    $this->factory->fromUser(UpdateFactory::FIRST_USER_ID, 'uz');

    foreach (range(1, 33) as $i) {
        routeUpdate($this->factory->command('/start'));
    }

    $notices = array_values(array_filter($this->api->calls(), fn (array $call): bool => $call[1]['text'] !== 'started'));
    expect(RouterProbe::$calls)->toHaveCount(30)
        ->and($notices)->toHaveCount(1)
        ->and($notices[0][1]['text'])->toBe('Soʻrovlar juda koʻp — bir daqiqa kuting.');
});

it('sends no call at all for the 100th update of a minute (case 8)', function (): void {
    $this->factory->known();
    $this->freezeTime();
    $this->registry->command('start', RouterStartHandler::class);
    $updates = array_map(fn (): array => $this->factory->callback('k1:nw'), range(1, 100));

    foreach ($updates as $update) {
        routeUpdate($update);
    }

    $answered = array_map(fn (array $call): string => $call[1]['callback_query_id'], answers($this->api));
    expect($answered)->toHaveCount(99)
        ->and($answered)->not->toContain($updates[99]['callback_query']['id']);
});

it('opens a new window after a minute, so the limit does not stay', function (): void {
    $this->freezeTime();
    $this->registry->command('start', RouterStartHandler::class);

    foreach (range(1, 31) as $i) {
        routeUpdate($this->factory->command('/start'));
    }

    $this->travel(61)->seconds();
    routeUpdate($this->factory->command('/start'));

    expect(RouterProbe::$calls)->toHaveCount(31);
});

it('limits free text by the hour and voice separately', function (): void {
    $this->freezeTime();
    $this->registry->message(UpdateKind::Text, RouterTextHandler::class)->message(UpdateKind::Voice, RouterVoiceHandler::class);

    foreach (range(1, 31) as $i) {
        $this->travel(61)->seconds();
        routeUpdate($this->factory->text('words'));
    }

    foreach (range(1, 11) as $i) {
        routeUpdate($this->factory->voice());
    }

    $handled = array_count_values(array_column(RouterProbe::$calls, 0));
    expect($handled)->toBe(['text' => 30, 'voice' => 10])
        ->and(array_filter($this->api->calls(), fn (array $call): bool => $call[0] === 'sendMessage'))->toHaveCount(2);
});

it('stores the premium flag and keeps no username (case 9)', function (): void {
    $this->registry->command('start', RouterStartHandler::class);
    $this->factory->fromUser(UpdateFactory::FIRST_USER_ID, 'ru', 'synthetic_name', true);

    routeUpdate($this->factory->command('/start'));

    $row = (array) DB::table('users')->first();
    expect($row['is_premium'])->toBeTruthy()
        ->and($row['has_username'])->toBeTruthy()
        ->and(Schema::hasColumn('users', 'username'))->toBeFalse()
        ->and(json_encode($row))->not->toContain('synthetic_name')
        ->and(json_encode($row))->not->toContain('Synthetic');
});

it('has one visible effect and counts the update once when the handler throws once, then succeeds (case 10)', function (): void {
    $this->registry->command('start', RouterStartHandler::class);
    RouterProbe::$failures = 1;
    $update = $this->factory->command('/start');

    expect(routeUpdate($update))->not->toBeNull()
        ->and(rerunUpdate($update['update_id']))->toBeNull();

    $user = User::query()->sole();
    expect($this->api->methods())->toBe(['sendMessage'])
        ->and(RouterProbe::$calls)->toBe([['start', '']])
        ->and(RateLimiter::attempts("bot:{$user->id}:interactive"))->toBe(1)
        ->and(RateLimiter::attempts("bot:{$user->id}:all"))->toBe(1);
});

it('sends each reply once when a later reply fails and the job retries (case 10, replies)', function (): void {
    $this->factory->known();
    $this->registry->callback('rt', RouterRetriedButton::class);
    $this->api->answer('editMessageText', FakeBotApi::error(400, 'Bad Request: synthetic refusal'));
    $update = $this->factory->callback('k1:rt', 501);

    expect(routeUpdate($update))->not->toBeNull()
        ->and(rerunUpdate($update['update_id']))->toBeNull();

    $edits = array_values(array_filter($this->api->calls(), fn (array $call): bool => $call[0] === 'editMessageText'));
    expect($this->api->methods())->toBe(['answerCallbackQuery', 'sendMessage', 'editMessageText', 'editMessageText'])
        ->and(answers($this->api))->toHaveCount(1)
        ->and($this->api->result(3)['message_id'] ?? null)->toBe(501)
        ->and($this->api->result(2))->toBeNull()
        ->and(RouterProbe::$calls)->toBe([['rt', ''], ['rt', '']])
        ->and(TelegramUpdate::query()->where('update_id', $update['update_id'])->sole()->status)->toBe(TelegramUpdateStatus::Done);
});

it('keeps one conversation and its message across a retry of a handler that begins it (case 10, conversation)', function (): void {
    $this->factory->known();
    $this->registry->callback('bg', RouterBeginningButton::class);
    $this->api->answer('editMessageText', FakeBotApi::error(400, 'Bad Request: synthetic refusal'));
    $update = $this->factory->callback('k1:bg', 501);

    expect(routeUpdate($update))->not->toBeNull()
        ->and(rerunUpdate($update['update_id']))->toBeNull();

    $sent = $this->api->result(1)['message_id'] ?? null;
    $conversation = firstUserConversation()->current();

    expect($this->api->methods())->toBe(['answerCallbackQuery', 'sendMessage', 'editMessageText', 'editMessageText'])
        ->and(RouterProbe::$calls)->toHaveCount(2)
        ->and(RouterProbe::$calls[1])->toBe(RouterProbe::$calls[0])
        ->and($conversation?->sid)->toBe(RouterProbe::$calls[0][1])
        ->and($sent)->toBeInt()
        ->and($conversation?->messageId)->toBe($sent)
        ->and($this->api->calls()[1][1]['reply_markup']['inline_keyboard'][0][0]['callback_data'])->toBe('k1:go:'.$conversation?->sid);
});

it('writes the recorded message into the conversation when a retry skips the send and the conversation has none', function (): void {
    $this->factory->known();
    $this->registry->callback('bg', RouterBeginningButton::class);
    $this->api->answer('editMessageText', FakeBotApi::error(400, 'Bad Request: synthetic refusal'));
    $update = $this->factory->callback('k1:bg', 501);
    routeUpdate($update);

    $store = firstUserConversation();
    $lost = $store->current();
    $lost->messageId = null;
    $store->update($lost);

    expect(rerunUpdate($update['update_id']))->toBeNull()
        ->and($this->api->methods())->toBe(['answerCallbackQuery', 'sendMessage', 'editMessageText', 'editMessageText'])
        ->and($store->current()?->messageId)->toBe($this->api->result(1)['message_id'] ?? null)
        ->and($store->current()?->messageId)->toBeInt();
});

it('keeps the count of a row apart from another row', function (): void {
    $this->factory->known();
    $this->registry->callback('rt', RouterRetriedButton::class);

    routeUpdate($this->factory->callback('k1:rt', 501));
    routeUpdate($this->factory->callback('k1:rt', 502));

    expect($this->api->methods())->toBe(['answerCallbackQuery', 'sendMessage', 'editMessageText', 'answerCallbackQuery', 'sendMessage', 'editMessageText']);
});

it('sends bot.common.error once with the support button after the third failure (case 11)', function (): void {
    $this->registry->command('start', RouterStartHandler::class);
    RouterProbe::$failures = 3;
    $update = $this->factory->command('/start');
    $last = routeUpdate($update);
    $last = rerunUpdate($update['update_id']) ?? $last;
    $last = rerunUpdate($update['update_id']) ?? $last;

    (new ProcessTelegramUpdateJob(ROUTER_BOT_ID, $update['update_id']))->failed($last);
    (new ProcessTelegramUpdateJob(ROUTER_BOT_ID, $update['update_id']))->failed($last);

    expect(TelegramUpdate::query()->sole()->status)->toBe(TelegramUpdateStatus::Failed)
        ->and($this->api->calls())->toBe([['sendMessage', [
            'chat_id' => UpdateFactory::FIRST_USER_ID,
            'text' => 'Что-то сломалось на моей стороне — простите. Попробуйте ещё раз чуть позже.',
            'parse_mode' => 'HTML',
            'reply_markup' => ['inline_keyboard' => [[['text' => '✉️ Написать в поддержку', 'url' => 'https://t.me/homi_support_test']]]],
        ]]]);
    $this->api->assertNoViolations();
});

it('shows the failure of a button as a toast, and sends nothing to a blocked user', function (): void {
    $this->registry->command('start', RouterStartHandler::class);
    $callback = $this->factory->callback('k1:nw');
    $this->factory->post($callback)->assertOk();
    $row = TelegramUpdate::query()->sole();

    app(UpdateProcessor::class)->failed($row->payload, $row, new RuntimeException('x'));

    expect($this->api->calls())->toBe([['answerCallbackQuery', ['callback_query_id' => $callback['callback_query']['id'], 'text' => 'Что-то сломалось на моей стороне — простите. Попробуйте ещё раз чуть позже.']]]);

    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    AccessGrant::query()->create(['user_id' => $user->id, 'state' => AccessGrantState::Blocked]);
    app(UpdateProcessor::class)->failed($row->payload, $row, new RuntimeException('x'));

    expect($this->api->calls())->toHaveCount(1);
});

it('stays silent while no handler is registered: no slow-down notice, no failure notice', function (): void {
    $this->freezeTime();

    foreach (range(1, 32) as $i) {
        routeUpdate($this->factory->command('/start'));
    }

    $update = $this->factory->text('words');
    $this->factory->post($update)->assertOk();
    $row = TelegramUpdate::query()->where('update_id', $update['update_id'])->sole();
    app(UpdateProcessor::class)->failed($row->payload, $row, new RuntimeException('x'));

    expect($this->api->calls())->toBe([]);
});

it('throws at boot when two handlers register one action, one command or one message kind (case 13)', function (Closure $register): void {
    expect(fn () => $register(new HandlerRegistry))->toThrow(LogicException::class);
})->with([
    'action cd' => [fn (HandlerRegistry $r) => $r->callback('cd', 'A')->callback('cd', 'B')],
    'command start' => [fn (HandlerRegistry $r) => $r->command('start', RouterStartHandler::class)->command('start', RouterRadarCommand::class)],
    'text' => [fn (HandlerRegistry $r) => $r->message(UpdateKind::Text, RouterTextHandler::class)->message(UpdateKind::Text, RouterVoiceHandler::class)],
    'fallback' => [fn (HandlerRegistry $r) => $r->messageFallback(RouterFallbackHandler::class)->messageFallback(RouterFallbackHandler::class)],
    'malformed action' => [fn (HandlerRegistry $r) => $r->callback('CD', 'A')],
    'malformed command' => [fn (HandlerRegistry $r) => $r->command('Start', RouterStartHandler::class)],
    'a command kind' => [fn (HandlerRegistry $r) => $r->message(UpdateKind::Command, RouterTextHandler::class)],
    'input amount' => [fn (HandlerRegistry $r) => $r->input(ConversationKind::WizardNew, 'amount', RouterAmountInput::class)->input(ConversationKind::WizardNew, 'amount', RouterTextHandler::class)],
    'malformed input' => [fn (HandlerRegistry $r) => $r->input(ConversationKind::Owner, 'Contact', RouterAmountInput::class)],
]);

it('counts an input registration as a handler, so the bot is no longer silent', function (): void {
    expect((new HandlerRegistry)->input(ConversationKind::WizardNew, 'amount', RouterAmountInput::class)->isEmpty())->toBeFalse()
        ->and((new HandlerRegistry)->isEmpty())->toBeTrue();
});

it('logs no Telegram id and no message text in a whole run (case 15)', function (): void {
    $this->freezeTime();
    $this->registry->command('start', RouterStartHandler::class)->messageFallback(RouterFallbackHandler::class);
    $this->factory->fromUser(UpdateFactory::FIRST_USER_ID + 9, 'en', 'synthetic_name');
    RouterProbe::$failures = 1;
    $start = $this->factory->command('/start', 'Synthetic payload');
    routeUpdate($start);
    rerunUpdate($start['update_id']);

    foreach (range(1, 31) as $i) {
        routeUpdate($this->factory->command('/unknowncmd', 'Synthetic private words'));
    }

    routeUpdate($this->factory->photo('Synthetic caption'));

    $all = json_encode($this->logged, JSON_UNESCAPED_UNICODE);
    expect($this->logged)->not->toBe([])
        ->and($all)->not->toContain((string) (UpdateFactory::FIRST_USER_ID + 9))
        ->and($all)->not->toContain('Synthetic')
        ->and($all)->not->toContain('synthetic_name')
        ->and($all)->not->toContain('unknowncmd');
});

it('hands a private message to its handler, else to the fallback (rows 6 and 7)', function (): void {
    $this->registry->message(UpdateKind::Text, RouterTextHandler::class)->messageFallback(RouterFallbackHandler::class);

    routeUpdate($this->factory->text('words'));
    routeUpdate($this->factory->photo());
    routeUpdate($this->factory->contact());

    expect(RouterProbe::$calls)->toBe([['text', 'text'], ['fallback', 'other_message'], ['fallback', 'contact']])
        ->and($this->api->methods())->toBe(['sendMessage', 'sendMessage'])
        ->and($this->api->calls()[0][1]['text'])->toBe('fallback &lt;reply&gt;');
});

it('answers bot.radar.soon instead of a marked handler while radars are off — a command each time, a text or a voice once a minute per user — and writes nothing else (case 16)', function (): void {
    ActionLogTestDatabase::ignoreTestTransaction();
    config(['radar.creation_enabled' => false]);
    $this->freezeTime();
    $this->registry->command('new', RouterRadarCommand::class, radar: true)
        ->message(UpdateKind::Text, RouterTextHandler::class, radar: true)
        ->message(UpdateKind::Voice, RouterVoiceHandler::class, radar: true);
    routeUpdate($this->factory->command('/help'));
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    routeUpdate($this->factory->command('/new'));
    routeUpdate($this->factory->command('/new'));
    routeUpdate($this->factory->text('двушка'));
    routeUpdate($this->factory->text('двушка'));
    routeUpdate($this->factory->voice());
    $this->travel(61)->seconds();
    routeUpdate($this->factory->voice());

    $soon = 'Радар скоро заработает. Мы включим уведомления о новых объявлениях в ближайшее время.';
    expect(RouterProbe::$calls)->toBe([])
        ->and($this->api->methods())->toBe(['sendMessage', 'sendMessage', 'sendMessage', 'sendMessage'])
        ->and(array_column(array_column($this->api->calls(), 1), 'text'))->toBe([$soon, $soon, $soon, $soon])
        ->and(firstUserConversation()->current())->toBeNull()
        ->and(collect($writes)->reject(fn (string $sql): bool => preg_match('/"?(telegram_updates|users)"?\s/i', $sql) === 1
            || preg_match('/^insert into "user_action_log"\s/i', $sql) === 1)->all())->toBe([])
        ->and(ActionLogEntry::query()->orderBy('id')->get()->map(fn (ActionLogEntry $e): string => $e->name.':'.($e->props['command'] ?? ''))->all())
        ->toBe(['bot_command:help', 'bot_command:new', 'bot_command:new']);
});

it('keeps radar.soon off when the switch reads as anything but true', function (mixed $value): void {
    config(['radar.creation_enabled' => $value]);
    $this->registry->command('new', RouterRadarCommand::class, radar: true);

    routeUpdate($this->factory->command('/new'));

    expect(RouterProbe::$calls)->toBe([])
        ->and($this->api->methods())->toBe(['sendMessage']);
})->with(['the string true' => ['true'], 'one' => [1], 'null' => [null]]);

it('calls every handler with the switch on, and an unmarked one with the switch off (case 17)', function (): void {
    $this->registry->command('new', RouterRadarCommand::class, radar: true)
        ->command('start', RouterStartHandler::class)
        ->message(UpdateKind::Text, RouterTextHandler::class, radar: true)
        ->message(UpdateKind::Voice, RouterVoiceHandler::class, radar: true);

    config(['radar.creation_enabled' => true]);
    routeUpdate($this->factory->command('/new'));
    routeUpdate($this->factory->text('двушка'));
    routeUpdate($this->factory->voice());
    config(['radar.creation_enabled' => false]);
    routeUpdate($this->factory->command('/start'));

    expect(array_column(RouterProbe::$calls, 0))->toBe(['new', 'text', 'voice', 'start'])
        ->and(json_encode($this->api->calls(), JSON_UNESCAPED_UNICODE))->not->toContain('Радар скоро');
});

it('ignores an update without a sender and a type it does not handle, without an error', function (): void {
    $this->registry->command('start', RouterStartHandler::class)->messageFallback(RouterFallbackHandler::class);
    $anonymous = $this->factory->command('/start');
    unset($anonymous['message']['from']);

    expect(routeUpdate($anonymous))->toBeNull()
        ->and(routeUpdate($this->factory->editedMessage()))->toBeNull()
        ->and(RouterProbe::$calls)->toBe([])
        ->and(User::query()->count())->toBe(0)
        ->and($this->api->calls())->toBe([]);
});

final class RouterCommandFallback implements CommandHandler
{
    public function handle(BotContext $ctx, string $payload): array
    {
        RouterProbe::$calls[] = ['command_fallback', (string) ($ctx->update->command()['name'] ?? '')];

        return [];
    }
}

final class RouterMemberHandler implements MessageHandler
{
    public function handle(BotContext $ctx, IncomingUpdate $update): array
    {
        RouterProbe::$calls[] = ['member', $update->kind()->value];

        return [];
    }
}

it('stores an unusable language code as none, handles the update and sends nothing (F1)', function (): void {
    $this->registry->message(UpdateKind::Text, RouterTextHandler::class);
    $this->factory->fromUser(UpdateFactory::FIRST_USER_ID, str_repeat('x', 40));

    expect(routeUpdate($this->factory->text('words')))->toBeNull();

    expect(User::query()->sole()->language_code)->toBeNull()
        ->and(TelegramUpdate::query()->sole()->status)->toBe(TelegramUpdateStatus::Done)
        ->and(RouterProbe::$calls)->toBe([['text', 'text']])
        ->and($this->api->calls())->toBe([]);
});

it('sends at most one failure notice per user in ten minutes (F1)', function (): void {
    $this->freezeTime();
    $this->registry->command('start', RouterStartHandler::class);

    foreach (range(1, 5) as $i) {
        $update = $this->factory->command('/start');
        $this->factory->post($update)->assertOk();
        $row = TelegramUpdate::query()->where('update_id', $update['update_id'])->sole();
        app(UpdateProcessor::class)->failed($row->payload, $row, new RuntimeException('x'));
    }

    expect($this->api->methods())->toBe(['sendMessage']);

    $this->travel(601)->seconds();
    $update = $this->factory->command('/start');
    $this->factory->post($update)->assertOk();
    $row = TelegramUpdate::query()->where('update_id', $update['update_id'])->sole();
    app(UpdateProcessor::class)->failed($row->payload, $row, new RuntimeException('x'));

    expect($this->api->methods())->toBe(['sendMessage', 'sendMessage']);
});

it('caps the failure notices of a sender without a user by the chat', function (): void {
    $this->freezeTime();
    $this->registry->command('start', RouterStartHandler::class);

    foreach (range(1, 3) as $i) {
        $update = $this->factory->command('/start');
        $this->factory->post($update)->assertOk();
        $row = TelegramUpdate::query()->where('update_id', $update['update_id'])->sole();
        app(UpdateProcessor::class)->failed($row->payload, $row, new RuntimeException('x'));
    }

    expect(User::query()->count())->toBe(0)
        ->and($this->api->methods())->toBe(['sendMessage']);
});

it('keeps the cap of a chat when its user row appears inside the window', function (): void {
    $this->freezeTime();
    $this->registry->command('start', RouterStartHandler::class);

    $update = $this->factory->command('/start');
    $this->factory->post($update)->assertOk();
    $row = TelegramUpdate::query()->where('update_id', $update['update_id'])->sole();
    User::query()->delete();
    app(UpdateProcessor::class)->failed($row->payload, $row, new RuntimeException('x'));

    User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    $this->travel(60)->seconds();
    $update = $this->factory->command('/start');
    $this->factory->post($update)->assertOk();
    $row = TelegramUpdate::query()->where('update_id', $update['update_id'])->sole();
    app(UpdateProcessor::class)->failed($row->payload, $row, new RuntimeException('x'));

    expect($this->api->methods())->toBe(['sendMessage']);
});

it('makes at most the silent limit of calls for a flood of buttons from a blocked user (F2)', function (): void {
    $this->freezeTime();
    $this->registry->command('start', RouterStartHandler::class);
    $user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    AccessGrant::query()->create(['user_id' => $user->id, 'state' => AccessGrantState::Blocked]);

    foreach (range(1, 150) as $i) {
        routeUpdate($this->factory->callback('k1:nw'));
    }

    expect(count($this->api->calls()))->toBe(99)
        ->and($this->api->methods())->each->toBe('answerCallbackQuery')
        ->and(array_filter(answers($this->api), fn (array $call): bool => isset($call[1]['text'])))->toBe([]);
});

it('makes no user for a button pressed by an unknown Telegram id, and bounds a flood of such presses per chat (WP-56 S13)', function (): void {
    $this->freezeTime();
    $this->registry->command('start', RouterStartHandler::class)->callback('nw', RouterRadarButton::class);

    foreach (range(1, 150) as $i) {
        routeUpdate($this->factory->callback('k1:nw', 501));
    }

    $methods = $this->api->methods();
    $alerts = array_filter(answers($this->api), fn (array $call): bool => ($call[1]['show_alert'] ?? false) === true);

    expect(User::query()->count())->toBe(0)
        ->and(RouterProbe::$calls)->toBe([])
        ->and(count($methods))->toBe(129)
        ->and(array_count_values($methods))->toBe(['answerCallbackQuery' => 99, 'editMessageReplyMarkup' => 30])
        ->and($alerts)->toHaveCount(30)
        ->and(array_values($alerts)[0][1]['text'])->toBe(BotText::plain('stale.alert', [], 'ru'));
});

it('ignores an update sent by a bot: no user, no handler (F5)', function (): void {
    $this->registry->command('start', RouterStartHandler::class)->messageFallback(RouterFallbackHandler::class);
    $update = $this->factory->command('/start');
    $update['message']['from']['is_bot'] = true;

    expect(routeUpdate($update))->toBeNull()
        ->and(User::query()->count())->toBe(0)
        ->and(RouterProbe::$calls)->toBe([])
        ->and($this->api->calls())->toBe([]);
});

it('answers bot.radar.soon instead of a radar-marked fallback while radars are off (F7)', function (): void {
    config(['radar.creation_enabled' => false]);
    $this->registry->commandFallback(RouterCommandFallback::class, radar: true)
        ->messageFallback(RouterFallbackHandler::class, radar: true);

    routeUpdate($this->factory->command('/whatever'));
    routeUpdate($this->factory->photo());

    expect(RouterProbe::$calls)->toBe([])
        ->and(array_column(array_column($this->api->calls(), 1), 'text'))->toBe([
            'Радар скоро заработает. Мы включим уведомления о новых объявлениях в ближайшее время.',
            'Радар скоро заработает. Мы включим уведомления о новых объявлениях в ближайшее время.',
        ]);

    config(['radar.creation_enabled' => true]);
    routeUpdate($this->factory->command('/whatever'));

    expect(RouterProbe::$calls)->toBe([['command_fallback', 'whatever']]);
});

it('hands an unknown command to the command fallback (row 2)', function (): void {
    $this->registry->command('start', RouterStartHandler::class)->commandFallback(RouterCommandFallback::class);

    routeUpdate($this->factory->command('/settings', 'x'));

    expect(RouterProbe::$calls)->toBe([['command_fallback', 'settings']])
        ->and(array_filter($this->logged, fn (array $r): bool => $r[1] === 'bot.command.unhandled'))->toBe([]);
});

it('hands a known user membership update to its handler, never to the message fallback (row 8)', function (): void {
    $this->registry->messageFallback(RouterFallbackHandler::class);
    User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);

    routeUpdate($this->factory->myChatMember('kicked'));

    expect(RouterProbe::$calls)->toBe([]);

    $this->registry->message(UpdateKind::ChatMember, RouterMemberHandler::class);
    routeUpdate($this->factory->myChatMember('member'));

    expect(RouterProbe::$calls)->toBe([['member', 'chat_member']])
        ->and($this->api->calls())->toBe([]);
});

it('sends no failure notice for a membership update', function (): void {
    $this->registry->command('start', RouterStartHandler::class);
    User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    $update = $this->factory->myChatMember('member');
    $this->factory->post($update)->assertOk();
    $row = TelegramUpdate::query()->sole();

    app(UpdateProcessor::class)->failed($row->payload, $row, new RuntimeException('x'));

    expect($this->api->calls())->toBe([]);
});

it('answers the button of an inline message silently, without the non-private handler', function (): void {
    $this->registry->nonPrivate(RouterNonPrivateHandler::class);
    $update = $this->factory->inlineCallback();

    expect(routeUpdate($update))->toBeNull()
        ->and(RouterProbe::$calls)->toBe([])
        ->and(User::query()->count())->toBe(0)
        ->and($this->api->calls())->toBe([['answerCallbackQuery', ['callback_query_id' => $update['callback_query']['id']]]]);
});

it('writes the support button label as plain text', function (): void {
    Lang::get('bot.common.error', [], 'ru');
    Lang::addLines(['bot.buttons.write_support' => 'Support & help'], 'ru');
    $this->registry->command('start', RouterStartHandler::class);
    $update = $this->factory->command('/start');
    $this->factory->post($update)->assertOk();
    $row = TelegramUpdate::query()->sole();

    app(UpdateProcessor::class)->failed($row->payload, $row, new RuntimeException('x'));

    expect($this->api->calls()[0][1]['reply_markup']['inline_keyboard'][0][0]['text'])->toBe('Support & help');
});

it('dispatches a decoded callback to the handler of its action and runs its replies (row 3)', function (): void {
    $this->factory->known();
    $this->registry->callback('cd', RouterCardHandler::class);
    $update = $this->factory->callback('k1:cd:256s:fv:1', 501);

    routeUpdate($update);

    expect(RouterProbe::$calls)->toBe([['cd', '256s:fv:1']])
        ->and($this->api->calls())->toBe([
            ['editMessageText', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'message_id' => 501, 'text' => 'saved', 'parse_mode' => 'HTML']],
            ['answerCallbackQuery', ['callback_query_id' => $update['callback_query']['id'], 'text' => 'Сохранил ✅']],
        ]);
});

it('answers silently once a callback whose handler returned no answer (case 4)', function (): void {
    $this->factory->known();
    $this->registry->callback('cd', RouterCardHandler::class);
    $update = $this->factory->callback('k1:cd:0:fv:1');

    routeUpdate($update);

    expect(RouterProbe::$calls)->toBe([['cd', '0:fv:1']])
        ->and($this->api->calls())->toBe([['answerCallbackQuery', ['callback_query_id' => $update['callback_query']['id']]]]);
});

it('hands a text to the input handler while the conversation awaits it, not to the text handler (case 12, row 5)', function (): void {
    $this->registry->message(UpdateKind::Text, RouterTextHandler::class)
        ->message(UpdateKind::Voice, RouterVoiceHandler::class)
        ->input(ConversationKind::WizardNew, 'amount', RouterAmountInput::class);
    routeUpdate($this->factory->text('before'));
    $store = firstUserConversation();
    $conversation = $store->begin(ConversationKind::WizardNew, 501);
    $conversation->awaiting = 'amount';
    $store->update($conversation);

    routeUpdate($this->factory->text('800'));
    routeUpdate($this->factory->voice());
    $store->begin(ConversationKind::Owner, 502);
    routeUpdate($this->factory->text('after'));

    expect(RouterProbe::$calls)->toBe([['text', 'text'], ['amount', 'text'], ['amount', 'voice'], ['text', 'text']]);
});

it('takes a registered input handler only for the awaited kind and the conversation kind', function (): void {
    $this->registry->message(UpdateKind::Text, RouterTextHandler::class)
        ->input(ConversationKind::Owner, 'contact', RouterAmountInput::class);
    $store = firstUserConversation();
    $conversation = $store->begin(ConversationKind::WizardNew, 501);
    $conversation->awaiting = 'contact';
    $store->update($conversation);

    routeUpdate($this->factory->text('words'));
    routeUpdate($this->factory->photo());

    expect(RouterProbe::$calls)->toBe([['text', 'text']]);
});

it('answers bot.radar.soon for a marked button and a marked input while radars are off, without the handler or an edit (case 16, callback half)', function (): void {
    config(['radar.creation_enabled' => false]);
    $this->registry->callback('nw', RouterRadarButton::class, radar: true)
        ->input(ConversationKind::WizardNew, 'amount', RouterAmountInput::class, radar: true);
    routeUpdate($this->factory->command('/help'));
    $store = firstUserConversation();
    $conversation = $store->begin(ConversationKind::WizardNew, 501);
    $conversation->awaiting = 'amount';
    $store->update($conversation);
    $writes = [];
    DB::listen(function (QueryExecuted $query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete)\b/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });

    $press = $this->factory->callback('k1:nw', 501);
    routeUpdate($press);
    routeUpdate($this->factory->callback('k1:nw', 501));
    routeUpdate($this->factory->text('800'));
    routeUpdate($this->factory->text('900'));

    $soon = 'Радар скоро заработает. Мы включим уведомления о новых объявлениях в ближайшее время.';
    expect(RouterProbe::$calls)->toBe([])
        ->and($this->api->methods())->toBe(['answerCallbackQuery', 'sendMessage', 'answerCallbackQuery', 'sendMessage', 'sendMessage'])
        ->and($this->api->calls()[0][1])->toBe(['callback_query_id' => $press['callback_query']['id']])
        ->and($this->api->calls()[1][1]['text'])->toBe($soon)
        ->and($this->api->calls()[4][1]['text'])->toBe($soon)
        ->and($store->current()?->sid)->toBe($conversation->sid)
        ->and($store->current()?->awaiting)->toBe('amount')
        ->and(collect($writes)->reject(fn (string $sql): bool => (bool) preg_match('/"?(telegram_updates|users)"?\s/i', $sql))->all())->toBe([]);
});

it('opens no conversation for a marked command or button while radars are off (case 16)', function (): void {
    config(['radar.creation_enabled' => false]);
    $this->registry->command('new', RouterRadarCommand::class, radar: true)->callback('nw', RouterRadarButton::class, radar: true);

    routeUpdate($this->factory->command('/new'));
    routeUpdate($this->factory->callback('k1:nw'));

    expect(RouterProbe::$calls)->toBe([])
        ->and(firstUserConversation()->current())->toBeNull();
});

it('gives a forged or stale radar button the outdated alert, not radar.soon, while radars are off (row 3 before DEC-51)', function (): void {
    $this->factory->known();
    config(['radar.creation_enabled' => false]);
    $this->registry->callback('nw', RouterRejectingButton::class, radar: true);
    $update = $this->factory->callback('k1:nw:forged', 501);

    routeUpdate($update);

    expect(RouterProbe::$calls)->toBe([['accepts', 'forged']])
        ->and($this->api->calls())->toBe([
            ['answerCallbackQuery', ['callback_query_id' => $update['callback_query']['id'], 'text' => 'Форма устарела — начните заново: /new', 'show_alert' => true]],
            ['editMessageReplyMarkup', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'message_id' => 501, 'reply_markup' => ['inline_keyboard' => []]]],
        ]);
});

it('answers bot.radar.soon to a contact awaited by a marked input while radars are off, every time, without the handler', function (): void {
    config(['radar.creation_enabled' => false]);
    $this->registry->input(ConversationKind::Owner, 'contact', RouterAmountInput::class, radar: true);
    $store = firstUserConversation();
    $conversation = $store->begin(ConversationKind::Owner, 501);
    $conversation->awaiting = 'contact';
    $store->update($conversation);

    routeUpdate($this->factory->contact());
    routeUpdate($this->factory->contact());

    $soon = 'Радар скоро заработает. Мы включим уведомления о новых объявлениях в ближайшее время.';
    expect(RouterProbe::$calls)->toBe([])
        ->and(array_column(array_column($this->api->calls(), 1), 'text'))->toBe([$soon, $soon])
        ->and($this->api->methods())->toBe(['sendMessage', 'sendMessage']);
});

it('calls a marked button and a marked input with the switch on (case 17, callback half)', function (): void {
    $this->factory->known();
    config(['radar.creation_enabled' => true]);
    $this->registry->callback('nw', RouterRadarButton::class, radar: true)
        ->input(ConversationKind::WizardNew, 'amount', RouterAmountInput::class, radar: true);
    routeUpdate($this->factory->callback('k1:nw'));
    $store = firstUserConversation();
    $conversation = $store->begin(ConversationKind::WizardNew, 501);
    $conversation->awaiting = 'amount';
    $store->update($conversation);
    routeUpdate($this->factory->text('800'));

    expect(RouterProbe::$calls)->toBe([['nw', ''], ['amount', 'text']])
        ->and(json_encode($this->api->calls(), JSON_UNESCAPED_UNICODE))->not->toContain('Радар скоро');
});

it('lets a failed reply fail the update, so the job retries', function (): void {
    $this->factory->known();
    $this->registry->callback('cd', RouterCardHandler::class);
    $this->api->answer('editMessageText', FakeBotApi::serverError(), FakeBotApi::serverError(), FakeBotApi::serverError());

    $failure = routeUpdate($this->factory->callback('k1:cd:256s:fv:1'));

    expect($failure)->toBeInstanceOf(UpdateProcessingFailed::class)
        ->and($failure?->getMessage())->toContain('ServerError');
});

it('raises ChatUnreachable when a notice of its own reaches a chat that blocked the bot, and ends the update done', function (): void {
    Event::fake([ChatUnreachable::class]);
    config(['radar.creation_enabled' => false]);
    $this->registry->command('new', RouterRadarCommand::class, radar: true);
    $this->api->answer('sendMessage', FakeBotApi::blocked());
    $update = $this->factory->command('/new');

    expect(routeUpdate($update))->toBeNull()
        ->and(TelegramUpdate::query()->where('update_id', $update['update_id'])->sole()->status)->toBe(TelegramUpdateStatus::Done);
    Event::assertDispatched(ChatUnreachable::class, fn ($event): bool => $event->userId === User::query()->sole()->id);
});

it('raises ChatUnreachable when a reply of a handler reaches a chat that blocked the bot', function (): void {
    Event::fake([ChatUnreachable::class]);
    $this->registry->messageFallback(RouterFallbackHandler::class);
    $this->api->answer('sendMessage', FakeBotApi::blocked());

    expect(routeUpdate($this->factory->photo()))->toBeNull();
    Event::assertDispatchedTimes(ChatUnreachable::class, 1);
});
