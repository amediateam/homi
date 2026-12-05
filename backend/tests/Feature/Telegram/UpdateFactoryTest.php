<?php

use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Tests\Support\Telegram\UpdateFactory;

/*
 * The test kit of WP-50 (KV-QA-003, rows 12 and 13 of "Unit — client and kit"). The file lives under `Feature`
 * because the stray-request guard is installed by `Tests\TestCase`.
 */

it('gives every update of one factory a rising unique update_id', function (): void {
    $factory = new UpdateFactory;
    $ids = array_map(fn (array $update): int => $update['update_id'], [
        $factory->command('/start', 'abc'),
        $factory->text(),
        $factory->callback('noop:1'),
        $factory->contact(),
        $factory->voice(),
        $factory->photo('caption'),
        $factory->myChatMember(),
        $factory->editedMessage(),
        $factory->inlineQuery(),
    ]);

    expect($ids)->toBe(range($ids[0], $ids[0] + 8));
});

it('gives a contact to the sender unless it is forwarded', function (): void {
    $factory = (new UpdateFactory)->fromUser(UpdateFactory::FIRST_USER_ID + 7, 'uz', 'someone', true);

    $own = $factory->contact();
    $forwarded = $factory->forwardedContact();

    expect($own['message']['contact']['user_id'])->toBe($own['message']['from']['id'])
        ->and($own['message']['contact']['phone_number'])->toBe(UpdateFactory::PHONE)
        ->and($own['message']['from'])->toMatchArray(['id' => UpdateFactory::FIRST_USER_ID + 7, 'language_code' => 'uz', 'username' => 'someone', 'is_premium' => true])
        ->and($forwarded['message']['contact']['user_id'])->not->toBe($forwarded['message']['from']['id'])
        ->and($forwarded['message'])->toHaveKey('forward_origin');
});

it('builds commands with their payload, group chats and the types outside the allowed list', function (): void {
    $factory = new UpdateFactory;

    expect($factory->command('/start', 'ref_1')['message']['text'])->toBe('/start ref_1')
        ->and($factory->inGroup()->text()['message']['chat'])->toMatchArray(['id' => UpdateFactory::GROUP_ID, 'type' => 'supergroup'])
        ->and(array_keys($factory->editedMessage()))->toBe(['update_id', 'edited_message'])
        ->and(array_keys($factory->inlineQuery()))->toBe(['update_id', 'inline_query'])
        ->and(array_keys($factory->chatMember()))->toBe(['update_id', 'chat_member']);
});

it('fails a test that makes an HTTP request no fake answers', function (): void {
    expect(fn () => Http::get('https://api.telegram.org/'))->toThrow(StrayRequestException::class);
});
