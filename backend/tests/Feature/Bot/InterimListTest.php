<?php

use App\Providers\TelegramServiceProvider;
use App\Telegram\Handlers\Contracts\CommandHandler;
use App\Telegram\Rendering\BotText;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\BotContext;
use App\Telegram\Updates\HandlerRegistry;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

final class InterimProbeFav implements CommandHandler
{
    public function handle(BotContext $ctx, string $payload): array
    {
        return [new SendMessage('own fav')];
    }
}

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot']);
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
});

/** @return list<array{0: string, 1: array<string, mixed>}> */
function interimMessages(FakeBotApi $api): array
{
    return array_values(array_filter($api->calls(), fn (array $call): bool => $call[0] !== 'answerCallbackQuery'));
}

it('has no interim handler or command list', function (): void {
    // An existing optimized Composer classmap can still point to the deleted file.
    expect(@class_exists('App\Telegram\Handlers\InterimHandler'))->toBeFalse()
        ->and(config()->has('bot.interim_commands'))->toBeFalse();
});

it('answers /subs and saved radar buttons through the radar switch', function (string $data): void {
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

it('answers /new and k1:nw through the radar switch', function (): void {
    config(['radar.creation_enabled' => false]);

    $this->factory->post($this->factory->command('/new'))->assertOk();
    $this->factory->post($this->factory->callback('k1:nw', 777))->assertOk();

    expect(array_column(interimMessages($this->api), 1))->toHaveCount(2)->each->toHaveKey('text', BotText::get('radar.soon', [], 'ru'));
});

it('routes a registered command to its handler', function (): void {
    app()->instance(HandlerRegistry::class, TelegramServiceProvider::handlers(new HandlerRegistry)->command('later', InterimProbeFav::class));

    $this->factory->post($this->factory->command('/later'))->assertOk();

    expect(interimMessages($this->api))->toBe([['sendMessage', ['chat_id' => UpdateFactory::FIRST_USER_ID, 'text' => 'own fav', 'parse_mode' => 'HTML']]]);
});

it('stays silent on unknown commands while dev027 is off', function (): void {
    $this->factory->post($this->factory->command('/later'))->assertOk();
    $this->factory->post($this->factory->command('/nosuch'))->assertOk();
    $this->factory->post($this->factory->text('/start@OtherBot'))->assertOk();

    expect($this->api->calls())->toBe([]);
});
