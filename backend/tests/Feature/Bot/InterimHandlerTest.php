<?php

use App\Providers\TelegramServiceProvider;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\HandlerRegistry;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-52, section 9 and feature row 8: a command of `bot.interim_commands` — whose package has not landed — gets one new
 * message `bot.interim.use_app` with `📱 Открыть приложение` (a `web_app` button to the Mini App) instead of silence;
 * `/new` and `k1:nw` left the list with WP-54 (the wizard), `/subs` and the saved radar's buttons (`k1:sb:…`, which WP-54
 * had registered here) with WP-55 (the radar screens), `/settings`, `/owner` and `/privacy` with WP-56, which leaves the
 * list empty. The mechanism stays for a later package: these cases put the unregistered probe command `/later` on the
 * list. None of these registrations is a radar entry (section 9): the radar switch of DEC-51 does not change them. A
 * registered command always wins over the list; a command outside it is unknown (silent while `dev027` is off).
 */

final class InterimProbeFav implements CommandHandler
{
    public function handle(BotContext $ctx, string $payload): array
    {
        return [new SendMessage('own fav')];
    }
}

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'bot.interim_commands' => ['later']]);
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
});

/** @return list<array{0: string, 1: array<string, mixed>}> */
function interimMessages(FakeBotApi $api): array
{
    return array_values(array_filter($api->calls(), fn (array $call): bool => $call[0] !== 'answerCallbackQuery'));
}

function interimMessage(string $locale): array
{
    return ['sendMessage', [
        'chat_id' => UpdateFactory::FIRST_USER_ID,
        'text' => BotText::get('interim.use_app', [], $locale),
        'parse_mode' => 'HTML',
        'reply_markup' => ['inline_keyboard' => [[['text' => BotText::plain('buttons.open_application', [], $locale), 'web_app' => ['url' => 'https://app.homi.test/']]]]],
    ]];
}

it('answers each interim command with the pointer to the Mini App, whatever the radar switch says', function (string $command, bool $radars): void {
    config(['radar.creation_enabled' => $radars]);

    $this->factory->post($this->factory->command('/'.$command))->assertOk();

    expect($this->api->calls())->toBe([interimMessage('ru')]);
    $this->api->assertNoViolations();
})->with(['later'])->with(['radars on' => [true], 'radars off' => [false]]);

it('answers in the language of the user', function (): void {
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, 'en');

    $factory->post($factory->command('/later'))->assertOk();

    expect($this->api->calls())->toBe([interimMessage('en')]);
});

it('no longer answers /subs and the saved radar\'s buttons: the radar screens of WP-55 took them over', function (string $data): void {
    config(['radar.creation_enabled' => false]);
    $callback = $this->factory->callback($data, 777);

    $this->factory->post($this->factory->command('/subs'))->assertOk();
    $this->factory->post($callback)->assertOk();

    expect(array_column(interimMessages($this->api), 1))->toHaveCount(2)->each->toHaveKey('text', BotText::get('radar.soon', [], 'ru'));
})->with(['k1:sb:0:ls', 'k1:sb:01JD8Y7Q3M2N4P5R6S7T8V9W0X:op']);

it('treats a saved radar\'s button with other arguments as outdated', function (string $data): void {
    $this->factory->post($this->factory->callback($data, 777))->assertOk();

    expect(array_column($this->api->calls(), 0))->not->toContain('sendMessage')
        ->and($this->api->calls()[0][1])->toHaveKey('show_alert');
})->with(['k1:sb', 'k1:sb:0', 'k1:sb:1:ls', 'k1:sb:0:op', 'k1:sb:01JD8Y7Q3M2N4P5R6S7T8V9W0X:ls', 'k1:sb:0:ls:x']);

it('no longer answers /new and k1:nw: the radar wizard of WP-54 took them over', function (): void {
    config(['radar.creation_enabled' => false]);

    $this->factory->post($this->factory->command('/new'))->assertOk();
    $this->factory->post($this->factory->callback('k1:nw', 777))->assertOk();

    expect(array_column(interimMessages($this->api), 1))->each->toHaveKey('text', BotText::get('radar.soon', [], 'ru'));
});

it('sends the text without the button while the Mini App address is unset', function (): void {
    config(['brand.miniapp_url' => null]);

    $this->factory->post($this->factory->command('/later'))->assertOk();

    expect($this->api->calls())->toBe([['sendMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'text' => BotText::get('interim.use_app', [], 'ru'), 'parse_mode' => 'HTML']]]);
});

it('lets a registered command win over the interim list', function (): void {
    app()->instance(HandlerRegistry::class, TelegramServiceProvider::handlers(new HandlerRegistry)->command('later', InterimProbeFav::class));

    $this->factory->post($this->factory->command('/later'))->assertOk();

    expect(interimMessages($this->api))->toBe([['sendMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'text' => 'own fav', 'parse_mode' => 'HTML']]]);
});

it('treats a command outside the list as unknown: nothing while dev027 is off', function (): void {
    config(['bot.interim_commands' => []]);

    $this->factory->post($this->factory->command('/later'))->assertOk();
    $this->factory->post($this->factory->command('/nosuch'))->assertOk();
    $this->factory->post($this->factory->text('/start@OtherBot'))->assertOk();

    expect($this->api->calls())->toBe([]);
});
