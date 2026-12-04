<?php

use App\Services\Telegram\PhoneHmac;
use App\Telegram\Updates\UpdateRedactor;
use Tests\Support\Telegram\UpdateFactory;

/*
 * WP-50, "Unit — UpdateRedactorTest" (KV-TG-003; BR-BOT-055, BR-BOT-081, BR-BOT-085, SEC-REQ-036): pure values, with
 * an injected pepper and no application.
 */

const REDACTOR_PEPPER = 'unit-test-pepper-0123456789-abcdefghij';

const NAME_KEYS = ['first_name', 'last_name', 'username', 'title', 'vcard', 'phone_number'];

function redactor(): UpdateRedactor
{
    return new UpdateRedactor(new PhoneHmac(REDACTOR_PEPPER));
}

/**
 * Every key at any depth of a value.
 *
 * @param  array<array-key, mixed>  $value
 * @return list<array-key>
 */
function keysDeep(array $value): array
{
    $keys = [];

    foreach ($value as $key => $item) {
        $keys[] = $key;

        if (is_array($item)) {
            array_push($keys, ...keysDeep($item));
        }
    }

    return $keys;
}

it('keeps a contact only as the keyed hash of its number, with its user id', function (): void {
    $stored = redactor()->beforeStore((new UpdateFactory)->contact(phone: '+998000000001'));

    expect($stored['message']['contact'])->toBe([
        'user_id' => UpdateFactory::FIRST_USER_ID,
        'phone_hmac' => hash_hmac('sha256', '+998000000001', REDACTOR_PEPPER),
    ])
        ->and(json_encode($stored))->not->toContain('998000000001')
        ->and(array_intersect(keysDeep($stored), NAME_KEYS))->toBe([]);
});

it('hashes the same number alike with spaces, dashes or without the plus', function (string $written): void {
    $factory = new UpdateFactory;

    expect(redactor()->beforeStore($factory->contact(phone: $written))['message']['contact']['phone_hmac'])
        ->toBe(redactor()->beforeStore($factory->contact(phone: '+998000000001'))['message']['contact']['phone_hmac']);
})->with(['998000000001', '+998 00 000 0001', '+998-00-000-00-01', ' 998 (00) 000 00 01 ']);

it('gives a contact without digits no hash and refuses a short pepper', function (): void {
    expect(redactor()->beforeStore((new UpdateFactory)->contact(phone: 'none'))['message']['contact']['phone_hmac'])->toBeNull()
        ->and(fn () => new PhoneHmac('short'))->toThrow(RuntimeException::class)
        ->and(fn () => new PhoneHmac(''))->toThrow(RuntimeException::class);
});

it('rebuilds a user from the allow-list and says only whether it has a username', function (): void {
    $stored = redactor()->beforeStore((new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID, 'uz', 'someone', true)->text());

    expect($stored['message']['from'])->toBe(['id' => UpdateFactory::FIRST_USER_ID, 'is_bot' => false, 'language_code' => 'uz', 'is_premium' => true, 'has_username' => true])
        ->and($stored['message']['chat'])->toBe(['id' => UpdateFactory::FIRST_USER_ID, 'type' => 'private', 'has_username' => true])
        ->and(json_encode($stored))->not->toContain('someone')
        ->and(json_encode($stored))->not->toContain('Synthetic"');
});

it('replaces a named forward origin with is_forwarded and leaves no name anywhere', function (): void {
    $stored = redactor()->beforeStore((new UpdateFactory)->forwardedContact());

    expect($stored['message']['is_forwarded'])->toBeTrue()
        ->and(array_intersect(keysDeep($stored), NAME_KEYS))->toBe([])
        ->and(array_intersect(keysDeep($stored), ['forward_origin', 'forward_from', 'forward_date', 'sender_user']))->toBe([])
        ->and(json_encode($stored))->not->toContain('Forwarded')
        ->and(json_encode($stored))->not->toContain('forwarded_owner');
});

it('redacts users and chats it finds anywhere: replies, callbacks, memberships, mentions, new members, groups', function (): void {
    $factory = new UpdateFactory;
    $named = ['id' => 77, 'is_bot' => false, 'first_name' => 'Named', 'last_name' => 'Person', 'username' => 'named_person', 'added_to_attachment_menu' => true, 'emoji_status_custom_emoji_id' => 'named-status'];
    $message = $factory->text('hello @someone');
    $message['message']['entities'] = [['type' => 'text_mention', 'offset' => 6, 'length' => 8, 'user' => $named]];
    $message['message']['reply_to_message'] = ['message_id' => 1, 'from' => $named, 'chat' => ['id' => 77, 'type' => 'private', 'first_name' => 'Named'], 'date' => 1, 'contact' => ['phone_number' => '+998000000009', 'first_name' => 'Named', 'user_id' => 77]];
    $message['message']['new_chat_members'] = [$named];
    $message['message']['left_chat_member'] = $named;
    $message['message']['sender_chat'] = ['id' => -100, 'type' => 'channel', 'title' => 'Named channel', 'username' => 'named_channel'];
    $message['message']['via_bot'] = ['id' => 5, 'is_bot' => true, 'first_name' => 'Bot', 'username' => 'named_bot'];
    $message['message']['users_shared'] = ['request_id' => 1, 'users' => [['user_id' => 77, 'first_name' => 'Named', 'username' => 'named_person']]];
    $renamed = $factory->inGroup()->text();
    unset($renamed['message']['text']);
    $renamed['message']['new_chat_title'] = 'Named new group';

    $stored = [
        redactor()->beforeStore($message),
        redactor()->beforeStore($factory->callback('radar:1')),
        redactor()->beforeStore($factory->myChatMember('member')),
        redactor()->beforeStore($factory->inGroup()->text()),
        redactor()->beforeStore($renamed),
    ];
    $json = json_encode($stored);

    expect(array_intersect(keysDeep($stored), NAME_KEYS))->toBe([])
        ->and($json)->not->toContain('Named')
        ->and($json)->not->toContain('named_')
        ->and($json)->not->toContain('998000000009')
        ->and($json)->not->toContain('Synthetic group')
        ->and($stored[0]['message']['entities'][0]['user'])->toBe(['id' => 77, 'is_bot' => false, 'has_username' => true])
        ->and($stored[0]['message']['reply_to_message']['contact']['phone_hmac'])->toBe(hash_hmac('sha256', '+998000000009', REDACTOR_PEPPER))
        ->and($stored[1]['callback_query']['data'])->toBe('radar:1')
        ->and($stored[2]['my_chat_member']['new_chat_member']['user'])->toBe(['id' => 900_000_001, 'is_bot' => true, 'has_username' => true])
        ->and($stored[3]['message']['chat'])->toBe(['id' => UpdateFactory::GROUP_ID, 'type' => 'supergroup', 'has_username' => false])
        ->and($stored[4]['message'])->not->toHaveKey('new_chat_title');
});

it('keeps the text before processing and removes it with every medium afterwards, keeping ids, types and dates', function (): void {
    $factory = new UpdateFactory;
    $text = redactor()->beforeStore($factory->text('Synthetic private words'));

    $processed = redactor()->afterProcessing($text);

    expect($text['message']['text'])->toBe('Synthetic private words')
        ->and($processed['update_id'])->toBe($text['update_id'])
        ->and($processed['message'])->toBe([
            'message_id' => $text['message']['message_id'],
            'from' => $text['message']['from'],
            'chat' => $text['message']['chat'],
            'date' => $text['message']['date'],
        ]);

    $linked = $factory->text('see https://example.com/private');
    $linked['message']['link_preview_options'] = ['url' => 'https://example.com/private', 'prefer_small_media' => true];

    foreach ([$factory->voice(), $factory->photo('Synthetic caption'), $factory->contact(), $factory->command('/start', 'ref'), $linked] as $update) {
        $after = redactor()->afterProcessing(redactor()->beforeStore($update));

        expect(array_intersect(keysDeep($after), ['text', 'caption', 'entities', 'voice', 'photo', 'contact', 'link_preview_options']))->toBe([])
            ->and(json_encode($after))->not->toContain('example.com')
            ->and($after['message']['date'])->toBe($update['message']['date']);
    }
});

it('removes the callback data and the text of its message after processing', function (): void {
    $after = redactor()->afterProcessing(redactor()->beforeStore((new UpdateFactory)->callback('radar:confirm:5')));

    expect($after['callback_query'])->not->toHaveKey('data')
        ->and($after['callback_query']['message'])->not->toHaveKey('text')
        ->and($after['callback_query']['message']['chat']['id'])->toBe(UpdateFactory::FIRST_USER_ID)
        ->and(json_encode($after))->not->toContain('radar:confirm');
});
