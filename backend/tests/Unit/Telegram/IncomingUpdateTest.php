<?php

use App\Enums\Telegram\UpdateKind;
use App\Telegram\Updates\IncomingUpdate;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-51, unit row 9: the router's view of a stored update — its kind, chat type, sender and command. A command is
 * `/[a-z_]+`, optionally `@<this bot>`; another bot's name, trailing characters in the name or Cyrillic look-alikes
 * make it plain text. Plain values only: the factory's arrays need no application.
 */

const THIS_BOT = 'homi_test_bot';

function incoming(array $update): IncomingUpdate
{
    return IncomingUpdate::fromArray($update, THIS_BOT);
}

it('reads a command addressed to this bot with its payload', function (): void {
    $update = incoming((new UpdateFactory)->text('/start@homi_test_bot s_web'));

    expect($update->kind())->toBe(UpdateKind::Command)
        ->and($update->command())->toBe(['name' => 'start', 'payload' => 's_web']);
});

it('reads a bare command and one in another case of the bot name', function (): void {
    expect(incoming((new UpdateFactory)->command('/help'))->command())->toBe(['name' => 'help', 'payload' => ''])
        ->and(incoming((new UpdateFactory)->text('/fav@HOMI_Test_Bot'))->command())->toBe(['name' => 'fav', 'payload' => ''])
        ->and(incoming((new UpdateFactory)->command('/start', '  s_web  '))->command())->toBe(['name' => 'start', 'payload' => 's_web']);
});

it('treats what is not a command of this bot as plain text', function (string $text): void {
    $update = incoming((new UpdateFactory)->text($text));

    expect($update->kind())->toBe(UpdateKind::Text)
        ->and($update->command())->toBeNull();
})->with([
    'another bot' => ['/start@OtherBot'],
    'another bot with payload' => ['/start@OtherBot s_web'],
    'trailing characters' => ['/start2'],
    'a dash in the name' => ['/start-now'],
    'Cyrillic look-alike' => ['/stаrt'],
    'all Cyrillic' => ['/старт'],
    'upper case' => ['/START'],
    'not at the start' => ['hi /start'],
    'slash only' => ['/'],
    'a name too long' => ['/'.str_repeat('a', 33)],
]);

it('tells each kind from its factory update', function (Closure $make, UpdateKind $kind): void {
    expect(incoming($make(new UpdateFactory))->kind())->toBe($kind);
})->with([
    'command' => [fn (UpdateFactory $f): array => $f->command('/start'), UpdateKind::Command],
    'text' => [fn (UpdateFactory $f): array => $f->text('двушка в Юнусабаде'), UpdateKind::Text],
    'voice' => [fn (UpdateFactory $f): array => $f->voice(), UpdateKind::Voice],
    'contact' => [fn (UpdateFactory $f): array => $f->contact(), UpdateKind::Contact],
    'forwarded contact' => [fn (UpdateFactory $f): array => $f->forwardedContact(), UpdateKind::Contact],
    'photo' => [fn (UpdateFactory $f): array => $f->photo('caption'), UpdateKind::OtherMessage],
    'callback' => [fn (UpdateFactory $f): array => $f->callback('k1:nw'), UpdateKind::Callback],
    'inline callback' => [fn (UpdateFactory $f): array => $f->inlineCallback(), UpdateKind::Callback],
    'my chat member' => [fn (UpdateFactory $f): array => $f->myChatMember('kicked'), UpdateKind::ChatMember],
    'edited message' => [fn (UpdateFactory $f): array => $f->editedMessage(), UpdateKind::Ignored],
    'inline query' => [fn (UpdateFactory $f): array => $f->inlineQuery(), UpdateKind::Ignored],
    'chat member' => [fn (UpdateFactory $f): array => $f->chatMember(), UpdateKind::Ignored],
]);

it('ignores a message without a sender', function (): void {
    $update = (new UpdateFactory)->text('/start');
    unset($update['message']['from']);

    expect(incoming($update)->kind())->toBe(UpdateKind::Ignored)
        ->and(incoming($update)->fromId())->toBeNull();
});

it('reads the sender, the chat and the message of a private update', function (): void {
    $update = incoming((new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID + 3, 'uz-UZ', 'someone', true)->text('salom'));

    expect($update->fromId())->toBe(UpdateFactory::FIRST_USER_ID + 3)
        ->and($update->languageCode())->toBe('uz-UZ')
        ->and($update->isPremium())->toBeTrue()
        ->and($update->hasUsername())->toBeTrue()
        ->and($update->chatType())->toBe('private')
        ->and($update->chatId())->toBe(UpdateFactory::FIRST_USER_ID + 3)
        ->and($update->messageId())->toBeInt()
        ->and($update->updateId())->toBe(500_000_001)
        ->and($update->isForwarded())->toBeFalse()
        ->and($update->callbackQueryId())->toBeNull();
});

it('reads the username flag the redactor leaves instead of the username', function (): void {
    $raw = (new UpdateFactory)->text('x');
    unset($raw['message']['from']['username'], $raw['message']['from']['first_name']);
    $raw['message']['from']['has_username'] = true;

    expect(incoming($raw)->hasUsername())->toBeTrue()
        ->and(incoming((new UpdateFactory)->text('x'))->hasUsername())->toBeFalse()
        ->and(incoming((new UpdateFactory)->text('x'))->isPremium())->toBeFalse();
});

it('reads a callback with its query id, data, chat and pressed message', function (): void {
    $update = incoming((new UpdateFactory)->callback('k1:cd:abc:fv:1', 77));

    expect($update->callbackQueryId())->toBe('5000000010')
        ->and($update->callbackData())->toBe('k1:cd:abc:fv:1')
        ->and($update->messageId())->toBe(77)
        ->and($update->chatType())->toBe('private')
        ->and($update->chatId())->toBe(UpdateFactory::FIRST_USER_ID);
});

it('has no chat for a callback of an inline message', function (): void {
    $update = incoming((new UpdateFactory)->inlineCallback());

    expect($update->chatType())->toBeNull()
        ->and($update->chatId())->toBeNull()
        ->and($update->fromId())->toBe(UpdateFactory::FIRST_USER_ID);
});

it('reads a group message and a forwarded one', function (): void {
    expect(incoming((new UpdateFactory)->inGroup()->text('/start'))->chatType())->toBe('supergroup')
        ->and(incoming((new UpdateFactory)->forwardedContact())->isForwarded())->toBeTrue();
});

it('has no command in a caption, a voice or a callback', function (): void {
    expect(incoming((new UpdateFactory)->photo('/start'))->command())->toBeNull()
        ->and(incoming((new UpdateFactory)->callback('/start'))->command())->toBeNull();
});

it('takes the language code by the rule of the initData verifier, else none', function (string $code, ?string $expected): void {
    expect(incoming((new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, $code)->text('x'))->languageCode())->toBe($expected);
})->with([
    'plain' => ['uz', 'uz'],
    'with a region' => ['pt-BR', 'pt-BR'],
    'eight characters' => ['en-GB123', 'en-GB123'],
    'nine characters' => ['en-GB1234', null],
    'oversized' => [str_repeat('x', 40), null],
    'Cyrillic' => ['ру', null],
    'a space' => ['ru RU', null],
    'empty' => ['', null],
]);

it('ignores an update sent by a bot', function (): void {
    $update = (new UpdateFactory)->command('/start');
    $update['message']['from']['is_bot'] = true;
    $callback = (new UpdateFactory)->callback('k1:nw');
    $callback['callback_query']['from']['is_bot'] = true;

    expect(incoming($update)->kind())->toBe(UpdateKind::Ignored)
        ->and(incoming($callback)->kind())->toBe(UpdateKind::Ignored);
});

it('reads a voice with its file id, duration, size and MIME type (WP-55), and none for any other update', function (): void {
    $factory = new UpdateFactory;
    $voice = $factory->voice();
    $voice['message']['voice'] += ['file_size' => 2048];
    $odd = $factory->voice();
    $odd['message']['voice']['mime_type'] = 'text/html';
    $odd['message']['voice']['duration'] = -4;

    expect(incoming($voice)->voice())->toBe(['file_id' => 'synthetic-voice-file', 'duration' => 3, 'file_size' => 2048, 'mime_type' => 'audio/ogg'])
        ->and(incoming($odd)->voice())->toBe(['file_id' => 'synthetic-voice-file', 'duration' => 0, 'file_size' => null, 'mime_type' => 'audio/ogg'])
        ->and(incoming($factory->text('двушка'))->voice())->toBeNull()
        ->and(incoming($factory->editedMessage())->voice())->toBeNull();
});

/** A press whose message has the given fields in place of its text. */
function incomingPressOn(array $message): IncomingUpdate
{
    $update = (new UpdateFactory)->callback('k1:nw', 300);
    unset($update['callback_query']['message']['text']);
    $update['callback_query']['message'] = [...$update['callback_query']['message'], ...$message];

    return incoming($update);
}

it('tells the kind of the pressed message, or that it is not given (WP-66)', function (array $message, ?bool $rich): void {
    expect(incomingPressOn($message)->callbackMessageIsRich())->toBe($rich);
})->with([
    'a rich message' => [['rich_message' => ['blocks' => []]], true],
    'a text' => [['text' => 'card'], false],
    'a photo' => [['photo' => [['file_id' => 'photo-300']], 'caption' => 'card'], false],
    'an inaccessible message' => [['date' => 0], null],
]);

it('gives the body of a pressed rich message and nothing of another one (WP-66)', function (): void {
    $rich = ['blocks' => [['type' => 'paragraph', 'text' => 'card']]];

    expect(incomingPressOn(['rich_message' => $rich])->callbackRichMessage())->toBe($rich)
        ->and(incomingPressOn(['text' => 'card'])->callbackRichMessage())->toBeNull()
        ->and(incoming((new UpdateFactory)->text('card'))->callbackRichMessage())->toBeNull();
});

it('lists the callback data of the pressed keyboard, and tells an empty one from one that is not given (WP-66)', function (): void {
    $rows = [
        [['text' => 'App', 'web_app' => ['url' => 'https://app.homi.test/']], ['text' => 'Map', 'callback_data' => 'k1:cd:255r:map']],
        [['text' => 'Post', 'url' => 'https://t.me/kanal_test/4001'], ['text' => 'Fav', 'callback_data' => 'k1:cd:255r:fv:1']],
    ];

    expect(incomingPressOn(['reply_markup' => ['inline_keyboard' => $rows]])->callbackMessageButtons())->toBe(['k1:cd:255r:map', 'k1:cd:255r:fv:1'])
        ->and(incomingPressOn(['reply_markup' => ['inline_keyboard' => []]])->callbackMessageButtons())->toBe([])
        ->and(incomingPressOn(['date' => 0])->callbackMessageButtons())->toBeNull();
});
