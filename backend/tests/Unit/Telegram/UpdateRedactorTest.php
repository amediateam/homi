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

it('keeps a contact only as the keyed hash of its number and whether it is the sender\'s own, never its user id (WP-56 S10)', function (): void {
    $factory = new UpdateFactory;
    $stored = redactor()->beforeStore($factory->contact(phone: '+998000000001'));
    $other = redactor()->beforeStore($factory->contact(UpdateFactory::FIRST_USER_ID + 7, '+998000000001'));
    $anonymous = $factory->contact(phone: '+998000000001');
    unset($anonymous['message']['contact']['user_id']);

    expect($stored['message']['contact'])->toBe([
        'is_own' => true,
        'phone_hmac' => hash_hmac('sha256', '+998000000001', REDACTOR_PEPPER),
    ])
        ->and($other['message']['contact']['is_own'])->toBeFalse()
        ->and(redactor()->beforeStore($anonymous)['message']['contact']['is_own'])->toBeFalse()
        ->and(json_encode($other))->not->toContain((string) (UpdateFactory::FIRST_USER_ID + 7))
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
            'date' => $text['message']['date'],
            'chat' => $text['message']['chat'],
            'from' => $text['message']['from'],
            'kind' => 'text',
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

/*
 * The processed form is an allow-list (security review L2): over an update with a marker in every string field the Bot
 * API can send in the three stored types, no string leaf survives except ids, types, statuses, the language and `kind`.
 */

const MARK = 'MARKER';

/** @return array<string, mixed> */
function markedUser(int $id): array
{
    return ['id' => $id, 'is_bot' => false, 'first_name' => MARK, 'last_name' => MARK, 'username' => MARK, 'language_code' => 'ru', 'is_premium' => true, 'added_to_attachment_menu' => true];
}

/** @return array<string, mixed> */
function markedMessage(int $depth = 0): array
{
    $message = [
        'message_id' => 5, 'message_thread_id' => 6, 'date' => 1_790_000_000, 'edit_date' => 1_790_000_010,
        'from' => markedUser(77),
        'sender_chat' => ['id' => -100, 'type' => 'channel', 'title' => MARK, 'username' => MARK],
        'chat' => ['id' => 77, 'type' => 'private', 'first_name' => MARK, 'username' => MARK, 'bio' => MARK],
        'sender_business_bot' => markedUser(78),
        'business_connection_id' => MARK,
        'forward_origin' => ['type' => 'user', 'date' => 1, 'sender_user' => markedUser(79)],
        'forward_from' => markedUser(79), 'forward_sender_name' => MARK, 'forward_signature' => MARK,
        'is_topic_message' => true, 'is_automatic_forward' => false, 'has_protected_content' => true,
        'media_group_id' => 'media-group-1',
        'external_reply' => ['origin' => ['type' => 'hidden_user', 'date' => 1, 'sender_user_name' => MARK], 'chat' => ['id' => 5, 'type' => 'group', 'title' => MARK]],
        'quote' => ['text' => MARK, 'position' => 0],
        'via_bot' => markedUser(80),
        'author_signature' => MARK,
        'text' => MARK,
        'entities' => [['type' => 'text_link', 'offset' => 0, 'length' => 3, 'url' => 'https://'.MARK], ['type' => 'text_mention', 'offset' => 0, 'length' => 3, 'user' => markedUser(81)], ['type' => 'custom_emoji', 'offset' => 0, 'length' => 1, 'custom_emoji_id' => MARK]],
        'link_preview_options' => ['url' => 'https://'.MARK],
        'caption' => MARK,
        'caption_entities' => [['type' => 'pre', 'offset' => 0, 'length' => 1, 'language' => MARK]],
        'animation' => ['file_id' => MARK, 'file_unique_id' => MARK, 'file_name' => MARK, 'mime_type' => MARK],
        'audio' => ['file_id' => MARK, 'performer' => MARK, 'title' => MARK],
        'document' => ['file_id' => MARK, 'file_name' => MARK, 'thumbnail' => ['file_id' => MARK]],
        'photo' => [['file_id' => MARK, 'file_unique_id' => MARK, 'width' => 1, 'height' => 1]],
        'sticker' => ['file_id' => MARK, 'emoji' => MARK, 'set_name' => MARK, 'type' => 'regular'],
        'video' => ['file_id' => MARK], 'video_note' => ['file_id' => MARK], 'voice' => ['file_id' => MARK, 'mime_type' => MARK],
        'contact' => ['phone_number' => '+998'.MARK, 'first_name' => MARK, 'last_name' => MARK, 'user_id' => 82, 'vcard' => MARK],
        'dice' => ['emoji' => MARK, 'value' => 3],
        'game' => ['title' => MARK, 'description' => MARK],
        'poll' => ['id' => MARK, 'question' => MARK, 'options' => [['text' => MARK, 'voter_count' => 0]], 'type' => 'regular', 'explanation' => MARK],
        'venue' => ['location' => ['latitude' => 41.3, 'longitude' => 69.2], 'title' => MARK, 'address' => MARK, 'foursquare_id' => MARK, 'google_place_id' => MARK],
        'location' => ['latitude' => 41.3, 'longitude' => 69.2, 'horizontal_accuracy' => 5],
        'new_chat_members' => [markedUser(83)], 'left_chat_member' => markedUser(84),
        'new_chat_title' => MARK,
        'pinned_message' => ['message_id' => 1, 'date' => 1, 'chat' => ['id' => 77, 'type' => 'private'], 'text' => MARK],
        'invoice' => ['title' => MARK, 'description' => MARK, 'start_parameter' => MARK, 'currency' => 'UZS', 'total_amount' => 1],
        'successful_payment' => ['currency' => 'UZS', 'total_amount' => 1, 'invoice_payload' => MARK, 'telegram_payment_charge_id' => MARK, 'provider_payment_charge_id' => MARK, 'order_info' => ['name' => MARK, 'phone_number' => MARK, 'email' => MARK, 'shipping_address' => ['country_code' => MARK, 'city' => MARK, 'street_line1' => MARK, 'post_code' => MARK]]],
        'users_shared' => ['request_id' => 1, 'users' => [['user_id' => 85, 'first_name' => MARK, 'username' => MARK]]],
        'chat_shared' => ['request_id' => 2, 'chat_id' => 86, 'title' => MARK, 'username' => MARK],
        'connected_website' => MARK,
        'write_access_allowed' => ['web_app_name' => MARK],
        'passport_data' => ['data' => [['type' => 'phone_number', 'phone_number' => MARK, 'data' => MARK, 'hash' => MARK]], 'credentials' => ['data' => MARK, 'hash' => MARK, 'secret' => MARK]],
        'web_app_data' => ['data' => MARK, 'button_text' => MARK],
        'reply_markup' => ['inline_keyboard' => [[['text' => MARK, 'url' => 'https://'.MARK], ['text' => MARK, 'callback_data' => MARK], ['text' => MARK, 'web_app' => ['url' => 'https://'.MARK]], ['text' => MARK, 'login_url' => ['url' => 'https://'.MARK]], ['text' => MARK, 'switch_inline_query' => MARK]]]],
    ];

    if ($depth === 0) {
        $message['reply_to_message'] = markedMessage(1);
    }

    return $message;
}

/** @return list<array<string, mixed>> */
function markedUpdates(): array
{
    return [
        ['update_id' => 1, 'message' => markedMessage()],
        ['update_id' => 2, 'callback_query' => ['id' => 'callback-1', 'from' => markedUser(77), 'message' => markedMessage(), 'inline_message_id' => 'inline-1', 'chat_instance' => '-123', 'data' => MARK, 'game_short_name' => MARK]],
        ['update_id' => 3, 'my_chat_member' => [
            'chat' => ['id' => -200, 'type' => 'supergroup', 'title' => MARK, 'username' => MARK],
            'from' => markedUser(77),
            'date' => 1,
            'old_chat_member' => ['status' => 'member', 'user' => markedUser(90)],
            'new_chat_member' => ['status' => 'administrator', 'user' => markedUser(90), 'custom_title' => MARK, 'can_manage_chat' => true, 'until_date' => 0],
            'invite_link' => ['invite_link' => 'https://t.me/+'.MARK, 'name' => MARK, 'creator' => markedUser(91), 'creates_join_request' => false, 'is_primary' => false, 'is_revoked' => false],
            'via_join_request' => true,
            'via_chat_folder_invite_link' => false,
        ]],
    ];
}

/**
 * Every string leaf of a value, keyed by its path.
 *
 * @param  array<array-key, mixed>  $value
 * @return array<string, string>
 */
function stringLeaves(array $value, string $path = ''): array
{
    $leaves = [];

    foreach ($value as $key => $item) {
        $at = $path === '' ? (string) $key : $path.'.'.$key;

        if (is_array($item)) {
            $leaves += stringLeaves($item, $at);
        } elseif (is_string($item)) {
            $leaves[$at] = $item;
        }
    }

    return $leaves;
}

it('keeps no string after processing but ids, types, statuses, the language and the kind', function (bool $storedFirst): void {
    foreach (markedUpdates() as $update) {
        $processed = redactor()->afterProcessing($storedFirst ? redactor()->beforeStore($update) : $update);
        $leaves = stringLeaves($processed);
        $keys = array_unique(array_map(fn (string $path): string => (string) last(explode('.', $path)), array_keys($leaves)));

        expect(array_filter($leaves, fn (string $leaf): bool => str_contains($leaf, MARK)))->toBe([])
            ->and(array_values(array_diff($keys, ['id', 'type', 'status', 'kind', 'language_code', 'inline_message_id', 'chat_instance', 'media_group_id'])))->toBe([])
            ->and(json_encode($processed))->not->toContain(MARK);
    }
})->with(['stored, then processed' => [true], 'processed as received' => [false]]);

it('keeps the structure of the three types after processing', function (): void {
    [$message, $callback, $member] = array_map(fn (array $update): array => redactor()->afterProcessing(redactor()->beforeStore($update)), markedUpdates());

    expect(array_keys($message['message']))->toBe(['message_id', 'message_thread_id', 'date', 'edit_date', 'chat', 'from', 'sender_chat', 'is_forwarded', 'is_topic_message', 'is_automatic_forward', 'has_protected_content', 'media_group_id', 'kind'])
        ->and($message['message']['kind'])->toBe('text')
        ->and($message['message']['from'])->toBe(['id' => 77, 'is_bot' => false, 'language_code' => 'ru', 'is_premium' => true, 'has_username' => true])
        ->and(array_keys($callback['callback_query']))->toBe(['id', 'from', 'message', 'inline_message_id', 'chat_instance'])
        ->and($callback['callback_query']['message']['kind'])->toBe('text')
        ->and($member['my_chat_member'])->toBe([
            'chat' => ['id' => -200, 'type' => 'supergroup', 'has_username' => true],
            'from' => ['id' => 77, 'is_bot' => false, 'language_code' => 'ru', 'is_premium' => true, 'has_username' => true],
            'date' => 1,
            'old_chat_member' => ['status' => 'member', 'user' => ['id' => 90, 'is_bot' => false, 'language_code' => 'ru', 'is_premium' => true, 'has_username' => true]],
            'new_chat_member' => ['status' => 'administrator', 'user' => ['id' => 90, 'is_bot' => false, 'language_code' => 'ru', 'is_premium' => true, 'has_username' => true]],
        ]);
});

it('names the kind of a message by the content it had', function (string $kind): void {
    $factory = new UpdateFactory;
    $update = match ($kind) {
        'photo' => $factory->photo('caption'),
        'contact' => $factory->contact(),
        'voice' => $factory->voice(),
        default => $factory->text(),
    };

    expect(redactor()->afterProcessing(redactor()->beforeStore($update))['message']['kind'])->toBe($kind);
})->with(['text', 'photo', 'contact', 'voice']);
