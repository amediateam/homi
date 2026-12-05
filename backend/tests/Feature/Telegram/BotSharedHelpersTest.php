<?php

use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Keyboards\SupportButton;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\CityNames;
use App\Telegram\Replies\NotUnderstoodReply;
use App\Telegram\Replies\SendMessage;

/*
 * WP-52, step 5: the support button (BTN-034; null while the contact is unset or not a username, SEC-REQ-019), the
 * not-understood reply (TXT-BOT-043 with BTN-030 and BTN-034, one per row; WP-55 reuses it) and the city names of the
 * welcome (LB-BOT-013: the catalogue name of a code wins over the reference name).
 */

it('builds the support button from the configured contact', function (): void {
    $keyboard = SupportButton::addTo(InlineKeyboard::make(), 'en', primary: true)->toArray();

    expect($keyboard['inline_keyboard'])->toBe([[['text' => '✉️ Write to support', 'url' => 'https://t.me/homi_support_test', 'style' => 'primary']]])
        ->and(SupportButton::url())->toBe('https://t.me/homi_support_test');
});

it('adds no support button while the contact is unset or not a username', function (?string $username): void {
    config(['brand.support_username' => $username]);

    expect(SupportButton::url())->toBeNull()
        ->and(SupportButton::addTo(InlineKeyboard::make(), 'ru')->isEmpty())->toBeTrue();
})->with(['unset' => [null], 'empty' => [''], 'too short' => ['abc'], 'a link' => ['https://t.me/x']]);

it('answers the not-understood text with the new-radar and support buttons, one per row', function (): void {
    $reply = NotUnderstoodReply::for('ru');

    expect($reply)->toBeInstanceOf(SendMessage::class)
        ->and($reply->text)->toBe(BotText::get('freetext.not_understood', [], 'ru'))
        ->and($reply->keyboard?->toArray()['inline_keyboard'])->toBe([
            [['text' => BotText::plain('buttons.new_radar', [], 'ru'), 'callback_data' => 'k1:nw']],
            [['text' => BotText::plain('buttons.write_support', [], 'ru'), 'url' => 'https://t.me/homi_support_test']],
        ]);
});

it('keeps the new-radar button alone while the support contact is unset', function (): void {
    config(['brand.support_username' => null]);

    expect(NotUnderstoodReply::for('en')->keyboard?->toArray()['inline_keyboard'])->toBe([
        [['text' => BotText::plain('buttons.new_radar', [], 'en'), 'callback_data' => 'k1:nw']],
    ]);
});

it('names a city by the catalogue, whatever the reference returns', function (string $code, string $reference, string $locale, string $expected): void {
    expect(CityNames::name($code, $reference, $locale))->toBe($expected);
})->with([
    'en over an Uzbek spelling' => ['tashkent', 'Toshkent', 'en', 'Tashkent'],
    'en region' => ['tashkent_region', 'Toshkent viloyati', 'en', 'Tashkent Region'],
    'en Kokand' => ['kokand', 'Qoʻqon', 'en', 'Kokand'],
    'en Fergana' => ['fergana', 'Fargʻona', 'en', 'Fergana'],
    'ru' => ['andijan', 'Andijan', 'ru', 'Андижан'],
    'an unknown code keeps the reference name' => ['samarkand', 'Самарканд', 'ru', 'Самарканд'],
]);
