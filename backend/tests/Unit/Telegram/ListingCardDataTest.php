<?php

use Tests\Support\Bot\CardFixtures;

it('returns null from postUrl for malformed channel handles or non-positive post ids', function (?string $channel, ?int $postId): void {
    $card = CardFixtures::data([
        'sourceChannel' => $channel,
        'sourcePostId' => $postId,
    ]);

    expect($card->postUrl())->toBeNull();
})->with([
    'invite link' => ['+invite', 4001],
    'share url' => ['share/url?url=https://evil.example', 4001],
    'slash' => ['a/b', 4001],
    'query' => ['x?y', 4001],
    'fragment' => ['x#y', 4001],
    '33-character handle' => [str_repeat('a', 33), 4001],
    '3-character handle' => ['abc', 4001],
    'digit-leading handle' => ['1abc', 4001],
    'underscore-leading handle' => ['_abc', 4001],
    'trailing newline' => ["valid_channel\n", 4001],
    'empty handle' => ['', 4001],
    'null handle' => [null, 4001],
    'zero post id' => ['valid_channel', 0],
    'negative post id' => ['valid_channel', -5],
    'null post id' => ['valid_channel', null],
]);

it('builds the t.me post link for valid channel handles and positive post ids', function (string $channel, int $postId): void {
    $card = CardFixtures::data([
        'sourceChannel' => $channel,
        'sourcePostId' => $postId,
    ]);

    expect($card->postUrl())->toBe("https://t.me/{$channel}/{$postId}");
})->with([
    'normal handle' => ['kanal_test', 4001],
    '4-character handle' => ['abcd', 1],
    '32-character handle' => [str_repeat('A', 32), 99],
    'mixed case with digits and underscore' => ['Tashkent_Rent_2026', 12345],
]);
