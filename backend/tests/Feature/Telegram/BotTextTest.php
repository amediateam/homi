<?php

use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\Html;
use App\Telegram\Rendering\MissingBotText;
use Illuminate\Support\Facades\Lang;

/*
 * WP-51, unit row 3: the translator wrapper of the bot. Every parameter is escaped unless it is `Html::raw()`, the
 * catalogue line itself is escaped too, the brand placeholders are filled from the brand layer and cannot be
 * overridden, and counted texts follow the plural rules of each language. Created under Feature: it reads `lang/`
 * and the configuration.
 */

beforeEach(function (): void {
    config([
        'brand.bot_username' => 'homi_test_bot',
        'brand.support_username' => 'homi_support_test',
        'brand.site_url' => 'https://homi.test',
        'brand.operator' => 'Test Operator',
    ]);
    Lang::addLines([
        'bot.probe.plain' => 'Привет, :name & пока',
        'bot.probe.brand' => ':brand · :bot · :support · :site · :operator',
        'bot.probe.days' => ':count день|:count дня|:count дней',
    ], 'ru');
    Lang::addLines(['bot.probe.days' => ':count kun'], 'uz');
    Lang::addLines(['bot.probe.days' => ':count day|:count days'], 'en');
});

it('escapes a parameter and the line itself', function (): void {
    expect(BotText::get('probe.plain', ['name' => '<script>alert(1)</script>'], 'ru'))
        ->toBe('Привет, &lt;script&gt;alert(1)&lt;/script&gt; &amp; пока');
});

it('keeps a raw fragment as it is', function (): void {
    expect(BotText::get('probe.plain', ['name' => Html::bold('Аня')], 'ru'))->toBe('Привет, <b>Аня</b> &amp; пока')
        ->and(BotText::get('probe.plain', ['name' => Html::raw('<i>x</i>')], 'ru'))->toBe('Привет, <i>x</i> &amp; пока');
});

it('fills the brand placeholders, and a parameter cannot override them', function (): void {
    expect(BotText::get('probe.brand', [], 'ru'))->toBe('HOMI · @homi_test_bot · @homi_support_test · homi.test · Test Operator')
        ->and(BotText::get('probe.brand', ['brand' => 'evil', 'bot' => '@evil', 'support' => '@evil', 'site' => 'evil.example', 'operator' => 'evil'], 'ru'))
        ->toBe('HOMI · @homi_test_bot · @homi_support_test · homi.test · Test Operator');
});

it('turns a number parameter into text without formatting it', function (): void {
    expect(BotText::get('probe.plain', ['name' => 18657], 'ru'))->toBe('Привет, 18657 &amp; пока');
});

it('throws on a missing key under testing', function (): void {
    BotText::get('probe.nothing_here', [], 'ru');
})->throws(MissingBotText::class);

it('throws on a key that names a group instead of a text', function (): void {
    BotText::get('probe', [], 'ru');
})->throws(MissingBotText::class);

it('chooses the plural form of each language and groups the count', function (int $count, string $ru, string $uz, string $en): void {
    expect(BotText::choice('probe.days', $count, [], 'ru'))->toBe($ru)
        ->and(BotText::choice('probe.days', $count, [], 'uz'))->toBe($uz)
        ->and(BotText::choice('probe.days', $count, [], 'en'))->toBe($en);
})->with([
    [1, '1 день', '1 kun', '1 day'],
    [2, '2 дня', '2 kun', '2 days'],
    [5, '5 дней', '5 kun', '5 days'],
    [21, '21 день', '21 kun', '21 days'],
    [1050, '1 050 дней', '1 050 kun', '1,050 days'],
]);

it('says whether a key exists in a locale without falling back', function (): void {
    expect(BotText::has('probe.plain', 'ru'))->toBeTrue()
        ->and(BotText::has('probe.plain', 'uz'))->toBeFalse()
        ->and(BotText::has('probe', 'ru'))->toBeFalse();
});
