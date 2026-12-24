<?php

use App\Telegram\Client\TelegramBot;
use App\Telegram\Client\TelegramException;
use Tests\Support\Telegram\FakeBotApi;
use Tests\Support\Telegram\JobHoldingBot;

/*
 * WP-50, "Unit — client and kit" rows 1, 6, 9 and 10 (created under Feature: `FakeBotApi` needs the HTTP fake): every
 * method of the method table sends its Bot API method name, the parameters reach Telegram as given, and a job that
 * holds the bot serialises without the token.
 */

beforeEach(function (): void {
    $this->api = FakeBotApi::install();
    $this->bot = app(TelegramBot::class);
});

it('sends the Bot API method of each wrapper', function (string $method, Closure $call): void {
    $call($this->bot);

    expect($this->api->methods())->toBe([$method]);
    $this->api->assertNoViolations();
})->with([
    'sendMessage' => ['sendMessage', fn (TelegramBot $bot) => $bot->sendMessage(['chat_id' => 1, 'text' => 'x'])],
    'sendPhoto' => ['sendPhoto', fn (TelegramBot $bot) => $bot->sendPhoto(['chat_id' => 1, 'photo' => 'file-id'])],
    'sendRichMessage' => ['sendRichMessage', fn (TelegramBot $bot) => $bot->sendRichMessage(['chat_id' => 1, 'rich_message' => ['blocks' => [['type' => 'paragraph', 'text' => 'x']]]])],
    'sendMediaGroup' => ['sendMediaGroup', fn (TelegramBot $bot) => $bot->sendMediaGroup(['chat_id' => 1, 'media' => [['type' => 'photo', 'media' => 'a'], ['type' => 'photo', 'media' => 'b']]])],
    'sendSticker' => ['sendSticker', fn (TelegramBot $bot) => $bot->sendSticker(['chat_id' => 1, 'sticker' => 'sticker-id'])],
    'sendVenue' => ['sendVenue', fn (TelegramBot $bot) => $bot->sendVenue(['chat_id' => 1, 'latitude' => 41.31, 'longitude' => 69.28, 'title' => 'Synthetic', 'address' => 'Synthetic street'])],
    'deleteMessage' => ['deleteMessage', fn (TelegramBot $bot) => $bot->deleteMessage(['chat_id' => 1, 'message_id' => 2])],
    'editMessageText' => ['editMessageText', fn (TelegramBot $bot) => $bot->editMessageText(['chat_id' => 1, 'message_id' => 2, 'text' => 'y'])],
    'editMessageCaption' => ['editMessageCaption', fn (TelegramBot $bot) => $bot->editMessageCaption(['chat_id' => 1, 'message_id' => 2, 'caption' => 'y'])],
    'editMessageMedia' => ['editMessageMedia', fn (TelegramBot $bot) => $bot->editMessageMedia(['chat_id' => 1, 'message_id' => 2, 'media' => ['type' => 'photo', 'media' => 'c']])],
    'editMessageReplyMarkup' => ['editMessageReplyMarkup', fn (TelegramBot $bot) => $bot->editMessageReplyMarkup(['chat_id' => 1, 'message_id' => 2, 'reply_markup' => ['inline_keyboard' => []]])],
    'answerCallbackQuery' => ['answerCallbackQuery', fn (TelegramBot $bot) => $bot->answerCallbackQuery(['callback_query_id' => 'q'])],
    'setMessageReaction' => ['setMessageReaction', fn (TelegramBot $bot) => $bot->setMessageReaction(['chat_id' => 1, 'message_id' => 2, 'reaction' => [['type' => 'emoji', 'emoji' => '👍']]])],
    'getFile' => ['getFile', fn (TelegramBot $bot) => $bot->getFile(['file_id' => 'f'])],
    'downloadFile' => ['downloadFile', fn (TelegramBot $bot) => $bot->downloadFile('voice/file_1.oga')],
    'getStickerSet' => ['getStickerSet', fn (TelegramBot $bot) => $bot->getStickerSet(['name' => 'homi_set'])],
    'leaveChat' => ['leaveChat', fn (TelegramBot $bot) => $bot->leaveChat(['chat_id' => -1])],
    'setMyCommands' => ['setMyCommands', fn (TelegramBot $bot) => $bot->setMyCommands(['commands' => [['command' => 'start', 'description' => 'Start']]])],
    'getMyCommands' => ['getMyCommands', fn (TelegramBot $bot) => $bot->getMyCommands()],
    'deleteMyCommands' => ['deleteMyCommands', fn (TelegramBot $bot) => $bot->deleteMyCommands()],
    'setChatMenuButton' => ['setChatMenuButton', fn (TelegramBot $bot) => $bot->setChatMenuButton(['menu_button' => ['type' => 'default']])],
    'getChatMenuButton' => ['getChatMenuButton', fn (TelegramBot $bot) => $bot->getChatMenuButton()],
    'getMe' => ['getMe', fn (TelegramBot $bot) => $bot->getMe()],
    'getMyName' => ['getMyName', fn (TelegramBot $bot) => $bot->getMyName()],
    'setMyName' => ['setMyName', fn (TelegramBot $bot) => $bot->setMyName(['name' => 'HOMI'])],
    'getMyDescription' => ['getMyDescription', fn (TelegramBot $bot) => $bot->getMyDescription()],
    'setMyDescription' => ['setMyDescription', fn (TelegramBot $bot) => $bot->setMyDescription(['description' => 'HOMI'])],
    'getMyShortDescription' => ['getMyShortDescription', fn (TelegramBot $bot) => $bot->getMyShortDescription()],
    'setMyShortDescription' => ['setMyShortDescription', fn (TelegramBot $bot) => $bot->setMyShortDescription(['short_description' => 'HOMI'])],
    'setWebhook' => ['setWebhook', fn (TelegramBot $bot) => $bot->setWebhook(['url' => 'https://hook.homi.test/telegram/webhook'])],
    'getWebhookInfo' => ['getWebhookInfo', fn (TelegramBot $bot) => $bot->getWebhookInfo()],
    'deleteWebhook' => ['deleteWebhook', fn (TelegramBot $bot) => $bot->deleteWebhook()],
    'savePreparedInlineMessage' => ['savePreparedInlineMessage', fn (TelegramBot $bot) => $bot->savePreparedInlineMessage(['user_id' => 1, 'result' => ['type' => 'article', 'id' => 'a', 'title' => 't', 'input_message_content' => ['message_text' => 'x']]])],
]);

it('sends an HTML message with an inline keyboard whose button has a style, and the validators pass', function (): void {
    $params = [
        'chat_id' => 10_000_001,
        'text' => '<b>Новое объявление</b> · $600/мес',
        'parse_mode' => 'HTML',
        'reply_markup' => ['inline_keyboard' => [[
            ['text' => 'Открыть', 'callback_data' => 'open:100012', 'style' => 'primary'],
        ]]],
    ];

    $sent = $this->bot->sendMessage($params);

    expect($sent['chat']['id'])->toBe(10_000_001)
        ->and($this->api->calls())->toBe([['sendMessage', $params]]);
    $this->api->assertNoViolations();
});

it('sends setMyCommands with a chat scope and a language code as given', function (): void {
    $params = [
        'commands' => [['command' => 'start', 'description' => 'Boshlash'], ['command' => 'help', 'description' => 'Yordam']],
        'scope' => ['type' => 'chat', 'chat_id' => 10_000_001],
        'language_code' => 'uz',
    ];

    expect($this->bot->setMyCommands($params))->toBeTrue();
    $this->api->assertSent('setMyCommands', $params);
});

it('sends sendPhoto with a file as multipart, with its caption and parse_mode', function (): void {
    $this->bot->sendPhoto(['chat_id' => 1, 'caption' => '<i>Synthetic</i>', 'parse_mode' => 'HTML'], ['photo' => ['contents' => 'jpeg-bytes', 'filename' => 'listing.jpg']]);

    $this->api->assertSent('sendPhoto', ['chat_id' => '1', 'caption' => '<i>Synthetic</i>', 'parse_mode' => 'HTML', 'photo' => '@file:listing.jpg']);
    $this->api->assertNoViolations();
});

it('answers true for an edit of an inline message, and refuses a result of the wrong type', function (): void {
    expect($this->bot->editMessageText(['inline_message_id' => 'im-1', 'text' => 'y']))->toBeTrue();

    $this->api->answer('deleteMessage', FakeBotApi::ok(['unexpected' => 'object']));
    expect(fn () => $this->bot->deleteMessage(['chat_id' => 1, 'message_id' => 2]))->toThrow(TelegramException::class, 'a result that is not true or false');
});

it('keeps the token out of a serialised job that holds the bot, which still works afterwards', function (): void {
    $job = new JobHoldingBot($this->bot);

    $serialized = serialize($job);
    $restored = unserialize($serialized);

    expect($serialized)->not->toContain('TEST-homi-synthetic-token')
        ->and($serialized)->not->toContain('123456789:')
        ->and($restored->bot->getMe()['username'])->toBe('homi_test_bot');
});
