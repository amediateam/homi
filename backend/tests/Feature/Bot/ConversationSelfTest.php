<?php

use App\Enums\Telegram\ConversationKind;
use App\Enums\Telegram\UpdateKind;
use App\Models\User;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Handlers\Contracts\MessageHandler;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\Html;
use App\Telegram\Replies\Alert;
use App\Telegram\Replies\EditMessage;
use App\Telegram\Replies\React;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Replies\SendSticker;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\HandlerRegistry;
use App\Telegram\Updates\IncomingUpdate;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-51, conversation tests 1 and 2: the runner proves itself against toy handlers that exist only here — an echo
 * with a keyboard, an edit, a toast, an alert, a sticker and a reaction — and fails a test whose handler answers a
 * button twice, makes a call no expectation consumed, edits a message the bot never sent or sends what Telegram would
 * refuse. The application's registry stays empty.
 */

final class ToyEcho implements CommandHandler
{
    public function handle(BotContext $ctx, string $payload): array
    {
        return [new SendMessage($payload, ToyKeyboards::main())];
    }
}

final class ToyKeyboards
{
    public static function main(): InlineKeyboard
    {
        return InlineKeyboard::make()
            ->callback('Edit', 'k1:ed')->primary()
            ->callback('Alert', 'k1:al')
            ->row()
            ->callback('Toast', 'k1:to')
            ->callback('Sticker', 'k1:sk')
            ->callback('Twice', 'k1:tw');
    }
}

final class ToyButtons implements CallbackHandler
{
    public function accepts(BotContext $ctx, CallbackPayload $p): bool
    {
        return $p->args === [] || $p->action === 'wz';
    }

    /**
     * Answers the button through the bot directly, which the responder cannot see, then returns a toast: two answers
     * reach Telegram without the responder's own check.
     *
     * @return list<Toast>
     */
    private static function answerBehindTheResponder(BotContext $ctx): array
    {
        $ctx->bot->answerCallbackQuery(['callback_query_id' => (string) $ctx->callbackQueryId]);

        return [new Toast('second')];
    }

    public function handle(BotContext $ctx, CallbackPayload $p): array
    {
        return match ($p->action) {
            'ed' => [new EditMessage(Html::bold('edited'), InlineKeyboard::make()->callback('Back', 'k1:ed'))],
            'al' => [new Alert(BotText::plain('stale.alert', [], $ctx->locale))],
            'to' => [new Toast(BotText::plain('toasts.saved', [], $ctx->locale))],
            'sk' => [new SendSticker('welcome'), new SendMessage('after the sticker')],
            'tw' => [new Toast('one'), new Toast('two')],
            'ex' => [new EditMessage('elsewhere', null, 999_999)],
            'bad' => [new SendMessage(Html::raw('<blink>bad</blink>'))],
            'dx' => self::answerBehindTheResponder($ctx),
            'wz' => $ctx->conversation()->matches($p->args[0] ?? '') ? [new EditMessage('step 2')] : [new Toast('stale')],
            default => [],
        };
    }
}

/** Begins a wizard before its first message exists, so the message carries the sid. */
final class ToyWizard implements CommandHandler
{
    public function handle(BotContext $ctx, string $payload): array
    {
        $conversation = $ctx->conversation()->begin(ConversationKind::WizardNew, null);

        return [(new SendMessage('step 1', InlineKeyboard::make()->callback('Next', 'k1:wz:'.$conversation->sid)))->forConversation($conversation)];
    }
}

final class ToyText implements MessageHandler
{
    public function handle(BotContext $ctx, IncomingUpdate $update): array
    {
        return [new React('👍')];
    }
}

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'telegram.assets.stickers.welcome' => ['set' => 'ToySet', 'index' => 0]]);
    Cache::forever('bot:asset:123456789:welcome', 'toy-sticker-file-id');
    $registry = (new HandlerRegistry)->command('echo', ToyEcho::class)->command('wizard', ToyWizard::class)->message(UpdateKind::Text, ToyText::class);

    foreach (['ed', 'al', 'to', 'sk', 'tw', 'ex', 'bad', 'dx', 'wz'] as $action) {
        $registry->callback($action, ToyButtons::class);
    }

    app()->instance(HandlerRegistry::class, $registry);
});

it('matches methods, texts, keyboards and answers of the toy handlers (case 1)', function (): void {
    conversation()
        ->send('/echo hi')->expectNew('hi', [['Edit', 'Alert'], ['Toast', 'Sticker', 'Twice']])
        ->press('Alert')->expectAlert('bot.stale.alert')
        ->press('Toast')->expectToast('bot.toasts.saved')
        ->press('Sticker')->expectSticker('welcome')->expectNew('after the sticker', [])->expectSilent()
        ->press('Edit')->expectEdit('<b>edited</b>', [['Back']])->expectSilent()
        ->pressOn(0, 'Back')->expectEdit('<b>edited</b>', [['Back']])->expectSilent()
        ->send('nice')->expectReaction('👍')
        ->pressData('garbage')->expectAlert('TXT-BOT-039')->expectKeyboardRemoved()
        ->expectNothing();
});

it('renders the expectations in the conversation locale', function (string $locale): void {
    conversation(locale: $locale)
        ->send('/echo hi')->expectNew('hi')
        ->press('Toast')->expectToast('bot.toasts.saved');

    expect(BotText::plain('toasts.saved', [], $locale))->not->toBe('');
})->with(['ru', 'uz', 'en']);

it('presses the newest keyboard by default', function (): void {
    conversation()
        ->send('/echo one')->expectNew('one')
        ->send('/echo two')->expectNew('two')
        ->press('Edit')->expectEdit('<b>edited</b>')->expectSilent()
        ->pressOn(0, 'Edit')->expectEdit('<b>edited</b>')->expectSilent();
});

it('fails a test whose handler answers a button twice (case 2)', function (): void {
    $conversation = conversation()->send('/echo hi')->expectNew('hi');

    expect(fn () => $conversation->press('Twice'))->toThrow(AssertionFailedError::class);
});

it('fails a test that leaves a call unexpected', function (): void {
    $conversation = conversation()->send('/echo hi');

    expect(fn () => $conversation->send('/echo again'))->toThrow(AssertionFailedError::class);
});

it('fails a test whose handler edits a message the bot never sent', function (): void {
    $conversation = conversation()->send('/echo hi')->expectNew('hi');

    expect(fn () => $conversation->pressData('k1:ex'))->toThrow(AssertionFailedError::class);
});

it('fails a test whose handler sends what Telegram would refuse', function (): void {
    $conversation = conversation()->send('/echo hi')->expectNew('hi');

    expect(fn () => $conversation->pressData('k1:bad'))->toThrow(AssertionFailedError::class);
});

it('fails on a wrong text, a wrong keyboard and a wrong kind of answer', function (Closure $wrong): void {
    expect(fn () => $wrong(conversation()))->toThrow(AssertionFailedError::class);
})->with([
    'text' => [fn ($c) => $c->send('/echo hi')->expectNew('bye')],
    'keyboard' => [fn ($c) => $c->send('/echo hi')->expectNew('hi', [['Edit']])],
    'toast for an alert' => [fn ($c) => $c->send('/echo hi')->expectNew('hi')->press('Alert')->expectToast('bot.stale.alert')],
    'new for an edit' => [fn ($c) => $c->send('/echo hi')->expectNew('hi')->press('Edit')->expectNew('<b>edited</b>')],
    'missing button' => [fn ($c) => $c->send('/echo hi')->expectNew('hi')->press('Nope')],
]);

it('fails by its own exactly-once check when a button is answered twice behind the responder', function (): void {
    $conversation = conversation()->send('/echo hi')->expectNew('hi');

    expect(fn () => $conversation->pressData('k1:dx'))->toThrow(AssertionFailedError::class, 'A pressed button must be answered exactly once.');
});

it('keeps the id of the message that starts a conversation, so its buttons edit it', function (): void {
    $conversation = conversation()->send('/wizard')->expectNew('step 1', [['Next']]);
    $sent = $conversation->api()->result(0)['message_id'];
    $user = User::query()->where('telegram_user_id', UpdateFactory::FIRST_USER_ID)->sole();

    expect(ConversationStore::for($user->id)->current()?->messageId)->toBe($sent);

    $conversation->press('Next')->expectEdit('step 2')->expectSilent();
});
