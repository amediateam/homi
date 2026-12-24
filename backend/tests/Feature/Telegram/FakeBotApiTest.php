<?php

use App\Telegram\Client\Exceptions\BadRequest;
use App\Telegram\Client\Exceptions\ChatUnreachable;
use App\Telegram\Client\Exceptions\MessageNotModified;
use App\Telegram\Client\Exceptions\ServerError;
use App\Telegram\Client\Exceptions\TooManyRequests;
use App\Telegram\Client\Exceptions\TransportError;
use App\Telegram\Client\Exceptions\Unauthorized;
use App\Telegram\Client\TelegramBot;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Support\Telegram\FakeBotApi;

/*
 * WP-50, "Unit — client and kit" rows 11 and 12 (created under Feature: the kit needs the HTTP fake): `FakeBotApi`
 * answers the Bot API for every later bot test, records `[method, params]` and validates each call that carries a
 * text, a caption or a keyboard the way Telegram would refuse it — a refused call is answered `400 Bad Request:
 * FakeBotApi refused …`, so the client throws `BadRequest` with that reason, and `violations()` keeps it.
 */

beforeEach(function (): void {
    $this->api = FakeBotApi::install();
    $this->bot = app(TelegramBot::class);
});

/** The reason of the BadRequest a refused call throws. */
function refusedBecause(Closure $send): string
{
    try {
        $send();
    } catch (BadRequest $e) {
        return $e->description;
    }

    test()->fail('The call was not refused.');
}

it('rejects each call Telegram would refuse, with a clear message', function (string $method, array $params, string $reason): void {
    $description = refusedBecause(fn () => $this->bot->client()->call($method, $params));

    expect($description)->toContain('FakeBotApi')->toContain($reason)
        ->and($this->api->violations())->not->toBe([])
        ->and(implode('; ', $this->api->violations()))->toContain($reason)
        ->and($this->api->calls())->toHaveCount(1)
        ->and(fn () => $this->api->assertNoViolations())->toThrow(AssertionFailedError::class);
})->with([
    'a 65-byte callback_data' => ['sendMessage', ['chat_id' => 1, 'text' => 'x', 'reply_markup' => ['inline_keyboard' => [[['text' => 'Go', 'callback_data' => str_repeat('a', 65)]]]]], 'callback_data is 65 bytes'],
    'a 64-byte callback_data of Cyrillic letters' => ['editMessageReplyMarkup', ['chat_id' => 1, 'message_id' => 2, 'reply_markup' => ['inline_keyboard' => [[['text' => 'Go', 'callback_data' => str_repeat('я', 33)]]]]], 'callback_data is 66 bytes'],
    'a 4 097-character text' => ['sendMessage', ['chat_id' => 1, 'text' => str_repeat('a', 4097)], 'text is 4097 UTF-16 code units'],
    'a text of 2 049 emoji, 4 098 UTF-16 code units' => ['sendMessage', ['chat_id' => 1, 'text' => str_repeat('😀', 2049)], 'text is 4098 UTF-16 code units'],
    'an empty text' => ['sendMessage', ['chat_id' => 1, 'text' => ''], 'text is empty'],
    'a 201-character callback answer' => ['answerCallbackQuery', ['callback_query_id' => 'q', 'text' => str_repeat('a', 201)], 'text is 201 UTF-16 code units (at most 200)'],
    '101 commands' => ['setMyCommands', ['commands' => array_map(fn (int $i): array => ['command' => "c{$i}", 'description' => 'd'], range(1, 101))], '101 commands (at most 100)'],
    'a command with a capital letter' => ['setMyCommands', ['commands' => [['command' => 'Start', 'description' => 'Start']]], 'the command Start is not 1 to 32 characters of a-z 0-9 _'],
    'a 33-character command' => ['setMyCommands', ['commands' => [['command' => str_repeat('a', 33), 'description' => 'x']]], 'is not 1 to 32 characters'],
    'a 257-character command description' => ['setMyCommands', ['commands' => [['command' => 'start', 'description' => str_repeat('a', 257)]]], 'the description of start is 257 characters (1 to 256)'],
    'an empty command description' => ['setMyCommands', ['commands' => [['command' => 'start', 'description' => '']]], 'the description of start is 0 characters (1 to 256)'],
    'a 513-character bot description' => ['setMyDescription', ['description' => str_repeat('a', 513)], 'description is 513 characters (at most 512)'],
    'a 121-character short description' => ['setMyShortDescription', ['short_description' => str_repeat('a', 121)], 'short_description is 121 characters (at most 120)'],
    'a 1 025-character caption' => ['sendPhoto', ['chat_id' => 1, 'photo' => 'file-id', 'caption' => str_repeat('a', 1025)], 'caption is 1025 UTF-16 code units'],
    '<script>' => ['sendMessage', ['chat_id' => 1, 'text' => 'Hi <script>x</script>', 'parse_mode' => 'HTML'], 'the tag <script> is not allowed'],
    'an unclosed <b>' => ['editMessageText', ['chat_id' => 1, 'message_id' => 2, 'text' => '<b>bold', 'parse_mode' => 'HTML'], 'the tag <b> is not closed'],
    'crossed tags' => ['sendMessage', ['chat_id' => 1, 'text' => '<b><i>x</b></i>', 'parse_mode' => 'HTML'], '</b> closes <i>'],
    'a bare <' => ['sendMessage', ['chat_id' => 1, 'text' => 'price < 500', 'parse_mode' => 'HTML'], 'a bare <'],
    'a bare &' => ['sendMessage', ['chat_id' => 1, 'text' => 'A & B', 'parse_mode' => 'HTML'], 'a bare &'],
    'an http:// button' => ['sendMessage', ['chat_id' => 1, 'text' => 'x', 'reply_markup' => ['inline_keyboard' => [[['text' => 'Open', 'url' => 'http://homi.uz']]]]], 'url is not https'],
    'an http:// web_app button' => ['sendMessage', ['chat_id' => 1, 'text' => 'x', 'reply_markup' => ['inline_keyboard' => [[['text' => 'App', 'web_app' => ['url' => 'http://app.homi.uz']]]]]], 'web_app.url is not https'],
    'an http:// web_app in a reply keyboard' => ['sendMessage', ['chat_id' => 1, 'text' => 'x', 'reply_markup' => ['keyboard' => [[['text' => 'App', 'web_app' => ['url' => 'http://app.homi.uz']]]]]], 'web_app.url is not https'],
    'a media group of one' => ['sendMediaGroup', ['chat_id' => 1, 'media' => [['type' => 'photo', 'media' => 'a']]], 'a media group has 1 items'],
    'a media group of eleven' => ['sendMediaGroup', ['chat_id' => 1, 'media' => array_fill(0, 11, ['type' => 'photo', 'media' => 'a'])], 'a media group has 11 items'],
    'a caption in a media group with bad HTML' => ['sendMediaGroup', ['chat_id' => 1, 'media' => [['type' => 'photo', 'media' => 'a', 'caption' => '<u>x', 'parse_mode' => 'HTML'], ['type' => 'photo', 'media' => 'b']]], 'the tag <u> is not closed'],
    'a long caption in editMessageMedia' => ['editMessageMedia', ['chat_id' => 1, 'message_id' => 2, 'media' => ['type' => 'photo', 'media' => 'a', 'caption' => str_repeat('a', 1025)]], 'caption is 1025 UTF-16 code units'],
    'a tg:// button on sendVenue' => ['sendVenue', ['chat_id' => 1, 'latitude' => 41.3, 'longitude' => 69.2, 'title' => 'x', 'address' => 'y', 'reply_markup' => ['inline_keyboard' => [[['text' => 'Go', 'url' => 'tg://resolve']]]]], 'url is not https'],
    'a rich message of 51 photos' => ['sendRichMessage', ['chat_id' => 1, 'rich_message' => ['blocks' => [['type' => 'slideshow', 'blocks' => array_fill(0, 51, ['type' => 'photo', 'photo' => ['type' => 'photo', 'media' => 'a']])]]]], '51 media (50 allowed)'],
    'a rich message of 32 769 characters' => ['editMessageText', ['chat_id' => 1, 'message_id' => 2, 'rich_message' => ['blocks' => [['type' => 'details', 'summary' => 'x', 'blocks' => [['type' => 'paragraph', 'text' => ['type' => 'bold', 'text' => str_repeat('я', 32768)]]]]]]], '32769 characters (32768 allowed)'],
    'a rich message without blocks' => ['sendRichMessage', ['chat_id' => 1, 'rich_message' => ['blocks' => []]], 'rich_message has no blocks'],
]);

it('lets a rich message at the limits of the Bot API through (WP-66)', function (): void {
    $this->bot->sendRichMessage(['chat_id' => 1, 'rich_message' => ['blocks' => [
        ['type' => 'slideshow', 'blocks' => array_fill(0, 50, ['type' => 'photo', 'photo' => ['type' => 'photo', 'media' => 'a']])],
        ['type' => 'paragraph', 'text' => str_repeat('я', 32768)],
    ]]]);

    $this->api->assertNoViolations();
});

it('lets a valid call through: entities, allowed tags, an expandable blockquote, a style and https buttons', function (): void {
    $text = '<b>2</b> <i>x</i> <u>u</u> <s>s</s> <tg-spoiler>s</tg-spoiler> <span class="tg-spoiler">s</span> <a href="https://homi.uz/l/1">link</a> '
        .'<code>c</code> <pre><code class="language-php">p</code></pre> <blockquote expandable>q</blockquote> <tg-time unix="1790000000" format="wDT">t</tg-time> &lt;&gt;&amp;&quot;&#39;';

    $this->bot->sendMessage([
        'chat_id' => 10_000_001,
        'text' => $text,
        'parse_mode' => 'HTML',
        'reply_markup' => ['inline_keyboard' => [[
            ['text' => 'Open', 'url' => 'https://t.me/homi_test_bot?startapp=l_1', 'style' => 'primary'],
            ['text' => 'App', 'web_app' => ['url' => 'https://app.homi.uz']],
            ['text' => 'Next', 'callback_data' => str_repeat('a', 64)],
        ]]],
    ]);

    $this->api->assertNoViolations();
    $this->api->assertSent('sendMessage', ['chat_id' => 10_000_001, 'parse_mode' => 'HTML']);
});

it('does not apply the HTML rules when parse_mode is absent', function (): void {
    $this->bot->sendMessage(['chat_id' => 1, 'text' => 'a < b & <script>']);

    $this->api->assertNoViolations();
});

it('counts the text after the HTML is parsed', function (): void {
    $this->bot->sendMessage(['chat_id' => 1, 'text' => '<b>'.str_repeat('a', 4096).'</b>', 'parse_mode' => 'HTML']);

    $this->api->assertNoViolations();
});

it('validates a multipart call as well: its keyboard is decoded first', function (): void {
    $reason = refusedBecause(fn () => $this->bot->sendPhoto(
        ['chat_id' => 1, 'caption' => 'x', 'reply_markup' => ['inline_keyboard' => [[['text' => 'Go', 'callback_data' => str_repeat('b', 65)]]]]],
        ['photo' => ['contents' => 'jpeg', 'filename' => 'p.jpg']],
    ));

    expect($reason)->toContain('callback_data is 65 bytes')
        ->and($this->api->calls()[0][1]['photo'])->toBe('@file:p.jpg')
        ->and($this->api->calls()[0][1]['reply_markup'])->toBe(['inline_keyboard' => [[['text' => 'Go', 'callback_data' => str_repeat('b', 65)]]]]);
});

it('answers as programmed, per method, in order, then with its default', function (): void {
    $this->api->answer('sendMessage',
        FakeBotApi::tooManyRequests(3),
        FakeBotApi::blocked(),
        FakeBotApi::notModified(),
        FakeBotApi::unauthorized(),
        FakeBotApi::serverError(),
        FakeBotApi::connectionFailure(),
    );
    config(['telegram.http.retries' => 0]);
    $send = fn () => $this->bot->sendMessage(['chat_id' => 1, 'text' => 'x']);

    expect($send)->toThrow(fn (TooManyRequests $e) => expect($e->retryAfter())->toBe(3))
        ->and($send)->toThrow(ChatUnreachable::class)
        ->and($send)->toThrow(MessageNotModified::class)
        ->and($send)->toThrow(Unauthorized::class)
        ->and($send)->toThrow(ServerError::class)
        ->and($send)->toThrow(TransportError::class)
        ->and($send()['chat']['id'])->toBe(1)
        ->and($this->api->methods())->toBe(array_fill(0, 7, 'sendMessage'));
});

it('answers getMe and getWebhookInfo from the configuration by default', function (): void {
    expect($this->bot->getMe())->toMatchArray(['id' => 123456789, 'is_bot' => true, 'username' => 'homi_test_bot'])
        ->and($this->bot->getWebhookInfo())->toMatchArray([
            'url' => 'https://hook.homi.test/telegram/webhook',
            'pending_update_count' => 0,
            'allowed_updates' => ['message', 'callback_query', 'my_chat_member'],
            'max_connections' => 40,
        ]);
});

it('asserts what was sent, in order, and nothing', function (): void {
    $this->api->assertNothingSent();

    $this->bot->answerCallbackQuery(['callback_query_id' => 'q1']);
    $this->bot->sendMessage(['chat_id' => 1, 'text' => 'one']);
    $this->bot->deleteMessage(['chat_id' => 1, 'message_id' => 5]);

    $this->api->assertSentInOrder(['answerCallbackQuery', 'deleteMessage']);
    $this->api->assertSent('sendMessage', fn (array $params): bool => $params['text'] === 'one');
    $this->api->assertNotSent('editMessageText');

    expect(fn () => $this->api->assertSentInOrder(['deleteMessage', 'answerCallbackQuery']))->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->api->assertNothingSent())->toThrow(AssertionFailedError::class)
        ->and(fn () => $this->api->assertSent('sendMessage', ['text' => 'two']))->toThrow(AssertionFailedError::class)
        ->and($this->api->calls())->toBe([
            ['answerCallbackQuery', ['callback_query_id' => 'q1']],
            ['sendMessage', ['chat_id' => 1, 'text' => 'one']],
            ['deleteMessage', ['chat_id' => 1, 'message_id' => 5]],
        ]);
});

it('records downloads and never the token', function (): void {
    $this->api->answer('downloadFile', FakeBotApi::file('voice-bytes'));

    expect($this->bot->downloadFile('voice/file_7.oga'))->toBe('voice-bytes')
        ->and($this->api->calls())->toBe([['downloadFile', ['file_path' => 'voice/file_7.oga']]])
        ->and(json_encode($this->api->calls()))->not->toContain('TEST-homi-synthetic-token');
});

it('fails a test that makes a real HTTP request (preventStrayRequests)', function (): void {
    expect(fn () => Http::get('https://example.invalid/'))->toThrow(StrayRequestException::class);
});

it('lets a text of exactly 4 096 UTF-16 code units and a valid command list through', function (): void {
    $this->bot->sendMessage(['chat_id' => 1, 'text' => str_repeat('😀', 2048)]);
    $this->bot->answerCallbackQuery(['callback_query_id' => 'q', 'text' => str_repeat('a', 200)]);
    $this->bot->setMyCommands(['commands' => [['command' => 'start', 'description' => 'Boshlash'], ['command' => 'my_radars_2', 'description' => str_repeat('a', 256)]]]);
    $this->bot->setMyShortDescription(['short_description' => str_repeat('a', 120)]);

    $this->api->assertNoViolations();
});

it('gives the result of each call, keeps the message id of an edit and the file id of a sent sticker (WP-51)', function (): void {
    $api = FakeBotApi::install();
    $bot = app(TelegramBot::class);

    $sent = $bot->sendMessage(['chat_id' => 1, 'text' => 'x']);
    $bot->editMessageText(['chat_id' => 1, 'message_id' => $sent['message_id'], 'text' => 'y']);
    $bot->sendSticker(['chat_id' => 1, 'sticker' => 'known-file-id']);
    $bot->sendSticker(['chat_id' => 1], ['sticker' => ['contents' => 'RIFF', 'filename' => 'welcome.webp']]);
    $api->answer('sendMessage', FakeBotApi::blocked());

    try {
        $bot->sendMessage(['chat_id' => 1, 'text' => 'z']);
    } catch (ChatUnreachable) {
    }

    expect($api->result(0)['message_id'])->toBe(1001)
        ->and($api->result(1)['message_id'])->toBe(1001)
        ->and($api->result(2)['sticker']['file_id'])->toBe('known-file-id')
        ->and($api->result(3)['sticker']['file_id'])->toBe('uploaded-sticker-file-id')
        ->and($api->result(4))->toBeNull()
        ->and($api->result(99))->toBeNull();
});
