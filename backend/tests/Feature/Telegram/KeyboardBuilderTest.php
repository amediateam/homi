<?php

use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Keyboards\ReplyKeyboard;
use Tests\Support\Telegram\FakeBotApi;

/*
 * WP-51, unit row 10 (BR-BOT-003, BR-BOT-004, BR-BOT-005): the keyboards the bot sends. Inline buttons carry data of
 * the codec's grammar (at most 64 bytes), `https` links on the allow-list, the Mini App's own address for a web app
 * button, the `style` field and the `✅ ` of a selected option; a reply keyboard offers the contact button and plain
 * labels, or removes itself. Created under Feature: the allow-list is read from the brand configuration.
 */

beforeEach(function (): void {
    config([
        'brand.site_url' => 'https://homi.test',
        'brand.miniapp_url' => 'https://app.homi.test/',
        'brand.bot_username' => 'homi_test_bot',
    ]);
});

it('builds rows of callback, link and web app buttons with their style', function (): void {
    $keyboard = InlineKeyboard::make()
        ->callback('Открыть', CallbackCodec::encode('ln', '256s', 'f'))->primary()
        ->callback('Удалить', 'k1:sb:0:dly')->danger()
        ->row()
        ->url('Поддержка', 'https://t.me/homi_support_test')
        ->webApp('Приложение', 'https://app.homi.test/ru/listing/100012');

    expect($keyboard->toArray())->toBe(['inline_keyboard' => [
        [
            ['text' => 'Открыть', 'callback_data' => 'k1:ln:256s:f', 'style' => 'primary'],
            ['text' => 'Удалить', 'callback_data' => 'k1:sb:0:dly', 'style' => 'danger'],
        ],
        [
            ['text' => 'Поддержка', 'url' => 'https://t.me/homi_support_test'],
            ['text' => 'Приложение', 'web_app' => ['url' => 'https://app.homi.test/ru/listing/100012']],
        ],
    ]])
        ->and(FakeBotApi::violationsOf('sendMessage', ['chat_id' => 1, 'text' => 'x', 'reply_markup' => $keyboard->toArray()]))->toBe([]);
});

it('marks a selected option with a check mark and leaves the others as they are', function (): void {
    $keyboard = InlineKeyboard::make()
        ->callback('выкл', 'k1:st:q:off')->selected(true)
        ->callback('22:00', 'k1:st:q:mk')->selected(false);

    expect(array_column($keyboard->toArray()['inline_keyboard'][0], 'text'))->toBe(['✅ выкл', '22:00']);
});

it('wraps a row at the maximum per row', function (): void {
    $keyboard = InlineKeyboard::make()->maxPerRow(2);

    foreach (['a', 'b', 'c', 'd', 'e'] as $i => $label) {
        $keyboard->callback($label, CallbackCodec::encode('ds', (string) $i));
    }

    expect(array_map(fn (array $row): array => array_column($row, 'text'), $keyboard->toArray()['inline_keyboard']))
        ->toBe([['a', 'b'], ['c', 'd'], ['e']]);
});

it('refuses callback data that is not the grammar or longer than 64 bytes', function (string $data): void {
    expect(fn () => InlineKeyboard::make()->callback('x', $data))->toThrow(InvalidArgumentException::class);
})->with([
    '65 bytes' => ['k1:sb:'.str_repeat('a', 26).':'.str_repeat('b', 26).':abcde'],
    'empty' => [''],
    'legacy' => ['noop:1'],
]);

it('refuses a link that is not https on the allow-list', function (string $url): void {
    expect(fn () => InlineKeyboard::make()->url('x', $url))->toThrow(InvalidArgumentException::class);
})->with([
    'http' => ['http://t.me/homi_support_test'],
    'foreign host' => ['https://evil.example/x'],
    'look-alike' => ['https://t.me.evil.example/x'],
    'tg scheme' => ['tg://resolve?domain=x'],
    'javascript' => ['javascript:alert(1)'],
    'user part' => ['https://user@t.me/x'],
]);

it('takes only the Mini App address for a web app button', function (string $url): void {
    expect(fn () => InlineKeyboard::make()->webApp('x', $url))->toThrow(InvalidArgumentException::class);
})->with([
    'site' => ['https://homi.test/ru'],
    'look-alike' => ['https://app.homi.test.evil.example/'],
    'http' => ['http://app.homi.test/'],
    'support' => ['https://t.me/homi_support_test'],
]);

it('refuses a web app button while no Mini App address is configured', function (): void {
    config(['brand.miniapp_url' => null]);

    expect(fn () => InlineKeyboard::make()->webApp('x', 'https://app.homi.test/'))->toThrow(InvalidArgumentException::class);
});

it('refuses an empty label and a modifier without a button', function (): void {
    expect(fn () => InlineKeyboard::make()->callback('', 'k1:nw'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => InlineKeyboard::make()->primary())->toThrow(LogicException::class);
});

it('builds the reply keyboard of the contact request and its removal', function (): void {
    expect(ReplyKeyboard::make()->requestContact('📱 Поделиться номером')->row()->text('Отмена')->toArray())->toBe([
        'keyboard' => [[['text' => '📱 Поделиться номером', 'request_contact' => true]], [['text' => 'Отмена']]],
        'resize_keyboard' => true,
        'one_time_keyboard' => true,
    ])
        ->and(ReplyKeyboard::remove()->toArray())->toBe(['remove_keyboard' => true]);
});

it('takes no path of the Mini App with a dot segment or an encoded dot or slash', function (string $url): void {
    expect(fn () => InlineKeyboard::make()->webApp('x', $url))->toThrow(InvalidArgumentException::class);
})->with([
    'parent' => ['https://app.homi.test/ru/../admin'],
    'parent at the end' => ['https://app.homi.test/ru/..'],
    'current' => ['https://app.homi.test/./ru'],
    'encoded dot' => ['https://app.homi.test/ru/%2e%2e/admin'],
    'encoded dot upper case' => ['https://app.homi.test/ru/%2E%2E/admin'],
    'encoded slash' => ['https://app.homi.test/ru%2Fadmin'],
    'encoded slash lower case' => ['https://app.homi.test/ru%2fadmin'],
    'backslash' => ['https://app.homi.test/ru\\admin'],
    'tab inside a dot segment' => ["https://app.homi.test/.\t./x"],
    'line feed inside a dot segment' => ["https://app.homi.test/.\n./x"],
    'carriage return' => ["https://app.homi.test/ru/\r/x"],
    'nul' => ["https://app.homi.test/ru/\0/x"],
    'delete' => ["https://app.homi.test/ru/\x7f/x"],
    'space' => ['https://app.homi.test/ru/. ./x'],
    'double-encoded dot' => ['https://app.homi.test/ru/%252e%252e/admin'],
    'double-encoded slash' => ['https://app.homi.test/ru%252Fadmin'],
]);

it('still takes a plain path and a query of the Mini App', function (): void {
    expect(InlineKeyboard::make()->webApp('x', 'https://app.homi.test/ru/listing/100012?from=bot.v1')->toArray()['inline_keyboard'][0][0]['web_app']['url'])
        ->toBe('https://app.homi.test/ru/listing/100012?from=bot.v1');
});

it('refuses a second style on one button', function (): void {
    expect(fn () => InlineKeyboard::make()->callback('x', 'k1:nw')->danger()->primary())->toThrow(LogicException::class)
        ->and(fn () => InlineKeyboard::make()->callback('x', 'k1:nw')->primary()->primary())->toThrow(LogicException::class);
});
