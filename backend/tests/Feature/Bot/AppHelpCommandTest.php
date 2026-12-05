<?php

use App\Enums\Telegram\ConversationKind;
use App\Services\Identity\UserResolver;
use App\Telegram\Conversations\ConversationStore;
use App\Telegram\Rendering\BotText;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-52, section 5 and feature row 9: `/app` (BOT-013) is TXT-BOT-009 with `📱 Открыть приложение` — a `web_app`
 * button in the default style to `MiniAppUrl::home()` (BTN-005); `/help` (BOT-019) is TXT-BOT-082 with the support
 * username in `:support` and `✉️ Написать в поддержку` — a `url` button, `primary`, to `https://t.me/<username>`
 * (BTN-034). While the support username is empty or not a username, `/help` answers `bot.help.unavailable` without a
 * button. Neither touches an open conversation; `/help@<bot>` is the same command.
 */

beforeEach(function (): void {
    config(['brand.bot_username' => 'homi_test_bot', 'brand.miniapp_url' => 'https://app.homi.test/', 'brand.support_username' => 'homi_support_test']);
    $this->api = FakeBotApi::install();
    $this->factory = new UpdateFactory;
});

/** @return array{0: string, 1: array<string, mixed>} */
function botMessage(string $text, ?array $keyboard = null): array
{
    return ['sendMessage', array_filter([
        'chat_id' => UpdateFactory::FIRST_USER_ID,
        'text' => $text,
        'parse_mode' => 'HTML',
        'reply_markup' => $keyboard === null ? null : ['inline_keyboard' => $keyboard],
    ], fn (mixed $value): bool => $value !== null)];
}

it('answers /app with the text and the Mini App button in the default style', function (string $locale): void {
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, $locale);

    $factory->post($factory->command('/app'))->assertOk();

    expect($this->api->calls())->toBe([botMessage(BotText::get('app.body', [], $locale), [[
        ['text' => BotText::plain('buttons.open_application', [], $locale), 'web_app' => ['url' => 'https://app.homi.test/']],
    ]])]);
})->with(['ru', 'uz', 'en']);

it('answers /app with the text only while the Mini App address is unset', function (): void {
    config(['brand.miniapp_url' => null]);

    $this->factory->post($this->factory->command('/app'))->assertOk();

    expect($this->api->calls())->toBe([botMessage(BotText::get('app.body', [], 'ru'))]);
});

it('answers /help with the support username and the primary support button', function (string $locale): void {
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, $locale);

    $factory->post($factory->command('/help@homi_test_bot'))->assertOk();

    expect($this->api->calls())->toBe([botMessage(BotText::get('help.body', [], $locale), [[
        ['text' => BotText::plain('buttons.write_support', [], $locale), 'url' => 'https://t.me/homi_support_test', 'style' => 'primary'],
    ]])])
        ->and($this->api->calls()[0][1]['text'])->toContain('@homi_support_test');
})->with(['ru', 'uz', 'en']);

it('answers /help with the fallback line and no button while the support username is unusable', function (?string $username): void {
    config(['brand.support_username' => $username]);

    $this->factory->post($this->factory->command('/help'))->assertOk();

    expect($this->api->calls())->toBe([botMessage(BotText::get('help.unavailable', [], 'ru'))])
        ->and(BotText::get('help.unavailable', [], 'ru'))->not->toContain('@');
})->with(['empty' => '', 'unset' => null, 'too short' => 'ab12', 'a hyphen' => 'homi-support', 'a link' => 'https://t.me/homi_support']);

it('leaves an open conversation as it is', function (string $command): void {
    $store = ConversationStore::for(app(UserResolver::class)->fromBotUpdate(UpdateFactory::FIRST_USER_ID, 'ru', false, false)->id);
    $open = $store->begin(ConversationKind::WizardNew, 1001, ['step' => 3]);

    $this->factory->post($this->factory->command($command))->assertOk();

    $current = $store->current();
    expect($current?->sid)->toBe($open->sid)
        ->and($current?->data)->toBe($open->data)
        ->and(array_column($this->api->calls(), 0))->toBe(['sendMessage']);
})->with(['/app', '/help']);
