<?php

use App\Telegram\Rendering\BotFormat;
use Carbon\CarbonImmutable;

/*
 * WP-51, unit row 4 (BR-BOT-008): numbers grouped as legacy writes them — `18 657` and `$1 000` in `ru` and `uz`,
 * `18,657` in `en` — and every date and time in Asia/Tashkent. Plain values only, so the test needs no application.
 */

it('groups a number by the locale', function (string $locale, int|float $value, string $expected): void {
    expect(BotFormat::number($value, $locale))->toBe($expected);
})->with([
    'ru' => ['ru', 18657, '18 657'],
    'uz' => ['uz', 18657, '18 657'],
    'en' => ['en', 18657, '18,657'],
    'ru, small' => ['ru', 650, '650'],
    'en, million' => ['en', 1234567, '1,234,567'],
    'ru, a float is rounded' => ['ru', 1049.6, '1 050'],
    'ru, negative' => ['ru', -94000, '-94 000'],
]);

it('writes dollars as legacy does', function (string $locale, int $value, string $expected): void {
    expect(BotFormat::money($value, $locale))->toBe($expected);
})->with([
    'ru' => ['ru', 1000, '$1 000'],
    'ru, sale' => ['ru', 94000, '$94 000'],
    'uz' => ['uz', 1000, '$1 000'],
    'en' => ['en', 1000, '$1,000'],
    'small' => ['ru', 650, '$650'],
]);

it('shows a UTC time in Asia/Tashkent', function (): void {
    $utc = CarbonImmutable::parse('2026-10-30 12:00:00', 'UTC');

    expect(BotFormat::dateTime($utc))->toBe('30.10 17:00')
        ->and(BotFormat::dateTime($utc, 'H:i'))->toBe('17:00')
        ->and(BotFormat::dateTime(CarbonImmutable::parse('2026-11-07 19:30:00', 'UTC')))->toBe('08.11 00:30');
});

it('treats an unknown locale as ru', function (): void {
    expect(BotFormat::number(18657, 'de'))->toBe('18 657');
});
