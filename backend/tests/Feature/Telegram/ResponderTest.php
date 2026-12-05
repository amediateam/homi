<?php

use App\Enums\Telegram\ConversationKind;
use App\Events\Telegram\ChatUnreachable;
use App\Models\User;
use App\Telegram\Assets\StickerRegistry;
use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ServerError;
use App\Telegram\Client\TelegramBot;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\Html;
use App\Telegram\Replies\Alert;
use App\Telegram\Replies\EditKeyboard;
use App\Telegram\Replies\EditMessage;
use App\Telegram\Replies\React;
use App\Telegram\Replies\Responder;
use App\Telegram\Replies\SendMediaGroup;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Replies\SendVenue;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-51, unit row 11 (BR-BOT-001, BR-BOT-002, BR-BOT-076): the responder runs a handler's replies in order. At most one
 * answer per callback; "not modified" is success and the answer still goes; a deleted or uneditable message is
 * skipped; a chat that blocked the bot raises `ChatUnreachable` and stops the list. A plain string is escaped, an
 * `HtmlString` is trusted; texts are cut to Telegram's limits.
 */

beforeEach(function (): void {
    config(['brand.site_url' => 'https://homi.test', 'brand.miniapp_url' => 'https://app.homi.test/', 'filesystems.disks.public.url' => 'https://cdn.homi.test']);
    $this->api = FakeBotApi::install();
    $this->user = User::factory()->telegram()->create(['telegram_user_id' => UpdateFactory::FIRST_USER_ID]);
    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event): void {
        $this->logged[] = [$event->level, $event->message, $event->context];
    });
});

function responderContext(User $user, bool $callback = true, ?int $ledgerRowId = null): BotContext
{
    $factory = new UpdateFactory;
    $update = $callback ? $factory->callback('k1:nw', 77) : $factory->text('x');

    return new BotContext(
        user: $user,
        locale: 'ru',
        chatId: UpdateFactory::FIRST_USER_ID,
        messageId: $callback ? 77 : 1,
        updateId: $update['update_id'],
        callbackQueryId: $callback ? (string) $update['callback_query']['id'] : null,
        update: IncomingUpdate::fromArray($update, 'homi_test_bot'),
        bot: app(TelegramBot::class),
        ledgerRowId: $ledgerRowId,
    );
}

it('edits the pressed message, then answers once with the toast', function (): void {
    $ctx = responderContext($this->user);
    $keyboard = InlineKeyboard::make()->callback('Назад', 'k1:nw');

    app(Responder::class)->send($ctx, [new EditMessage(Html::raw('<b>Шаг 2</b>'), $keyboard), new Toast('Сохранил ✅')]);

    expect($this->api->calls())->toBe([
        ['editMessageText', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'message_id' => 77, 'text' => '<b>Шаг 2</b>', 'parse_mode' => 'HTML', 'reply_markup' => $keyboard->toArray()]],
        ['answerCallbackQuery', ['callback_query_id' => $ctx->callbackQueryId, 'text' => 'Сохранил ✅']],
    ])
        ->and($ctx->answered())->toBeTrue();
});

it('shows an alert with show_alert', function (): void {
    $ctx = responderContext($this->user);

    app(Responder::class)->send($ctx, [new EditMessage('x'), new Alert('Форма устарела — начните заново: /new')]);

    expect($this->api->calls()[1])->toBe(['answerCallbackQuery', ['callback_query_id' => $ctx->callbackQueryId, 'text' => 'Форма устарела — начните заново: /new', 'show_alert' => true]]);
});

it('throws on a second answer under testing', function (): void {
    $ctx = responderContext($this->user);

    expect(fn () => app(Responder::class)->send($ctx, [new Toast('a'), new Toast('b')]))->toThrow(LogicException::class)
        ->and($this->api->methods())->toBe(['answerCallbackQuery']);

    $answered = responderContext($this->user);
    $answered->markAnswered();

    expect(fn () => app(Responder::class)->send($answered, [new SilentAnswer]))->toThrow(LogicException::class);
});

it('counts "message is not modified" as success and still answers', function (): void {
    $this->api->answer('editMessageText', FakeBotApi::notModified());
    $ctx = responderContext($this->user);

    app(Responder::class)->send($ctx, [new EditMessage('same'), new Toast('ok')]);

    expect($this->api->methods())->toBe(['editMessageText', 'answerCallbackQuery'])
        ->and($ctx->answered())->toBeTrue();
});

it('skips an edit of a deleted or uneditable message with an info record', function (): void {
    $this->api->answer('editMessageReplyMarkup', FakeBotApi::error(400, 'Bad Request: message to edit not found'));
    $this->api->answer('editMessageText', FakeBotApi::error(400, "Bad Request: message can't be edited"));
    $ctx = responderContext($this->user);

    app(Responder::class)->send($ctx, [new EditKeyboard(null), new EditMessage('x'), new SilentAnswer]);

    expect($this->api->methods())->toBe(['editMessageReplyMarkup', 'editMessageText', 'answerCallbackQuery'])
        ->and(array_column(array_filter($this->logged, fn (array $r): bool => $r[1] === 'bot.reply.edit_skipped'), 0))->toBe(['info', 'info']);
});

it('raises ChatUnreachable and stops the list when the user blocked the bot', function (): void {
    Event::fake([ChatUnreachable::class]);
    $this->api->answer('sendMessage', FakeBotApi::blocked());
    $ctx = responderContext($this->user, callback: false);

    app(Responder::class)->send($ctx, [new SendMessage('one'), new SendMessage('two')]);

    expect($this->api->methods())->toBe(['sendMessage']);
    Event::assertDispatched(ChatUnreachable::class, fn (ChatUnreachable $event): bool => $event->userId === $this->user->id);
});

it('escapes a plain text and trusts an HtmlString', function (): void {
    $ctx = responderContext($this->user, callback: false);

    app(Responder::class)->send($ctx, [new SendMessage('<b>a & b</b>'), new SendMessage(Html::bold('c'), silent: true)]);

    expect($this->api->calls()[0][1]['text'])->toBe('&lt;b&gt;a &amp; b&lt;/b&gt;')
        ->and($this->api->calls()[1][1])->toBe(['chat_id' => UpdateFactory::FIRST_USER_ID, 'text' => '<b>c</b>', 'parse_mode' => 'HTML', 'disable_notification' => true]);
    $this->api->assertNoViolations();
});

it('cuts a text to 4 096, a caption to 1 024 and a toast to 200 units', function (): void {
    $ctx = responderContext($this->user);

    app(Responder::class)->send($ctx, [
        new SendMessage(str_repeat('я', 5000)),
        new SendMediaGroup(['https://cdn.homi.test/a.jpg', 'https://cdn.homi.test/b.jpg'], str_repeat('ж', 2000)),
        new Toast(str_repeat('ш', 300)),
    ]);

    $calls = $this->api->calls();
    expect(mb_strlen($calls[0][1]['text']))->toBe(4096)
        ->and(mb_strlen($calls[1][1]['media'][0]['caption']))->toBe(1024)
        ->and(mb_strlen($calls[2][1]['text']))->toBe(200);
    $this->api->assertNoViolations();
});

it('sends a venue and a reaction', function (): void {
    $ctx = responderContext($this->user, callback: false);

    app(Responder::class)->send($ctx, [new SendVenue(41.31, 69.28, '3-комн. квартира · Чиланзар · $600', 'Чиланзар-19'), new React('👍')]);

    expect($this->api->calls())->toBe([
        ['sendVenue', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'latitude' => 41.31, 'longitude' => 69.28, 'title' => '3-комн. квартира · Чиланзар · $600', 'address' => 'Чиланзар-19']],
        ['setMessageReaction', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'message_id' => 1, 'reaction' => [['type' => 'emoji', 'emoji' => '👍']]]],
    ]);
});

it('removes a keyboard with an empty one', function (): void {
    $ctx = responderContext($this->user);

    app(Responder::class)->send($ctx, [new EditKeyboard(null)]);

    expect($this->api->calls()[0])->toBe(['editMessageReplyMarkup', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'message_id' => 77, 'reply_markup' => ['inline_keyboard' => []]]]);
});

it('ignores an answer that came too late, and goes on', function (): void {
    $this->api->answer('answerCallbackQuery', FakeBotApi::error(400, 'Bad Request: query is too old and response timeout expired or query ID is invalid'));
    $ctx = responderContext($this->user);

    app(Responder::class)->send($ctx, [new Alert('x'), new EditKeyboard(null)]);

    expect($this->api->methods())->toBe(['answerCallbackQuery', 'editMessageReplyMarkup'])
        ->and($ctx->answered())->toBeTrue();
});

it('lets an unknown failure through, so the job retries', function (): void {
    $this->api->answer('sendMessage', FakeBotApi::serverError(), FakeBotApi::serverError(), FakeBotApi::serverError());
    $ctx = responderContext($this->user, callback: false);

    expect(fn () => app(Responder::class)->send($ctx, [new SendMessage('x')]))->toThrow(ServerError::class);
});

it('refuses a reply it does not know', function (): void {
    $ctx = responderContext($this->user, callback: false);

    expect(fn () => app(Responder::class)->send($ctx, ['a string']))->toThrow(InvalidArgumentException::class);
});

it('skips on a retry of the same ledger row the replies already done, and keeps the button answered', function (): void {
    $this->api->answer('editMessageText', FakeBotApi::error(400, 'Bad Request: synthetic refusal'));
    $replies = fn (): array => [new Toast('ok'), new SendMessage('new'), new EditMessage('edited')];
    $first = responderContext($this->user, ledgerRowId: 7);

    expect(fn () => app(Responder::class)->send($first, $replies()))->toThrow(BadRequest::class);

    $retry = responderContext($this->user, ledgerRowId: 7);
    app(Responder::class)->send($retry, $replies());

    expect($this->api->methods())->toBe(['answerCallbackQuery', 'sendMessage', 'editMessageText', 'editMessageText'])
        ->and($retry->answered())->toBeTrue();
});

it('forgets the count of a row after an hour', function (): void {
    $this->freezeTime();
    app(Responder::class)->send(responderContext($this->user, callback: false, ledgerRowId: 8), [new SendMessage('one')]);
    $this->travel(3601)->seconds();
    app(Responder::class)->send(responderContext($this->user, callback: false, ledgerRowId: 8), [new SendMessage('one')]);

    expect($this->api->methods())->toBe(['sendMessage', 'sendMessage']);
});

it('skips a second answer and an answer to an update that is not a button outside tests, with a warning', function (): void {
    $responder = new Responder(app(StickerRegistry::class), strict: false);
    $button = responderContext($this->user);
    $message = responderContext($this->user, callback: false);

    $responder->send($button, [new Toast('a'), new Toast('b'), new SendMessage('after')]);
    $responder->send($message, [new Alert('x'), new SendMessage('after')]);

    $skipped = array_values(array_filter($this->logged, fn (array $r): bool => $r[1] === 'bot.reply.answer_skipped'));
    expect($this->api->methods())->toBe(['answerCallbackQuery', 'sendMessage', 'sendMessage'])
        ->and(array_column($skipped, 0))->toBe(['warning', 'warning'])
        ->and(array_column(array_column($skipped, 2), 'reason'))->toBe(['already answered', 'not a callback']);
});

it('writes the id of a sent message into the conversation it starts', function (): void {
    $ctx = responderContext($this->user, callback: false);
    $conversation = $ctx->conversation()->begin(ConversationKind::WizardNew, null);

    app(Responder::class)->send($ctx, [(new SendMessage('step 1'))->forConversation($conversation)]);

    expect($ctx->conversation()->current()?->messageId)->toBe($this->api->result(0)['message_id'])
        ->and($ctx->conversation()->current()?->sid)->toBe($conversation->sid);
});

it('leaves a newer conversation alone when the one a message starts was replaced', function (): void {
    $ctx = responderContext($this->user, callback: false);
    $old = $ctx->conversation()->begin(ConversationKind::WizardNew, null);
    $new = $ctx->conversation()->begin(ConversationKind::Owner, null);

    app(Responder::class)->send($ctx, [(new SendMessage('step 1'))->forConversation($old)]);

    expect($ctx->conversation()->current()?->sid)->toBe($new->sid)
        ->and($ctx->conversation()->current()?->messageId)->toBeNull();
});

it('takes a Telegram file id or an https address of the media CDN for an album, nothing else', function (string $photo, bool $valid): void {
    $build = fn (): SendMediaGroup => new SendMediaGroup([$photo, 'AgACAgIAAxkBAAIBX2Zsynthetic_file-id']);

    $valid ? expect($build()->photos)->toHaveCount(2) : expect($build)->toThrow(InvalidArgumentException::class);
})->with([
    'file id' => ['AgACAgIAAxkBAAIBX2Zsynthetic-id', true],
    'CDN' => ['https://cdn.homi.test/listings/1/a.jpg', true],
    'CDN in upper case' => ['https://CDN.homi.test/a.jpg', true],
    'http CDN' => ['http://cdn.homi.test/a.jpg', false],
    'foreign host' => ['https://evil.example/a.jpg', false],
    'look-alike' => ['https://cdn.homi.test.evil.example/a.jpg', false],
    'user part' => ['https://user@cdn.homi.test/a.jpg', false],
    'port' => ['https://cdn.homi.test:8443/a.jpg', false],
    'attach' => ['attach://photo', false],
    'empty' => ['', false],
]);
