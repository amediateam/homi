<?php

use App\Telegram\Rendering\FlowLine;
use Tests\TestCase;

/*
 * WP-54 step 10, unit test 5: the flow line of the review (TXT-BOT-028, BR-BOT-040). No listing in the week → the
 * "не было" line; 1 … 6 a week → `N объявления за неделю`; 7 and more → `≈round(week / 7) объявления в день`, with
 * the plural forms of each locale.
 */

uses(TestCase::class);

it('words the week in ru', function (int $week, string $line): void {
    expect(FlowLine::for($week, 'ru'))->toBe($line);
})->with([
    [0, '📡 За последнюю неделю таких объявлений не было — радар будет срабатывать редко.'],
    [1, '📡 По последней неделе — 1 объявление за неделю: радар будет срабатывать нечасто.'],
    [2, '📡 По последней неделе — 2 объявления за неделю: радар будет срабатывать нечасто.'],
    [6, '📡 По последней неделе — 6 объявлений за неделю: радар будет срабатывать нечасто.'],
    [7, '📡 По последней неделе — ≈1 объявление в день (дубли из разных каналов — одной карточкой).'],
    [21, '📡 По последней неделе — ≈3 объявления в день (дубли из разных каналов — одной карточкой).'],
    [140, '📡 По последней неделе — ≈20 объявлений в день (дубли из разных каналов — одной карточкой).'],
]);

it('rounds the daily rate to the nearest whole number', function (): void {
    expect(FlowLine::for(10, 'ru'))->toContain('≈1 объявление в день')
        ->and(FlowLine::for(11, 'ru'))->toContain('≈2 объявления в день');
});

it('words the week in uz and en with their plural forms', function (int $week, string $uz, string $en): void {
    expect(FlowLine::for($week, 'uz'))->toContain($uz)
        ->and(FlowLine::for($week, 'en'))->toContain($en);
})->with([
    [0, 'boʻlmadi', 'There were no such listings'],
    [1, 'haftasiga 1 ta', '1 listing a week'],
    [6, 'haftasiga 6 ta', '6 listings a week'],
    [7, 'kuniga ≈1 ta', '≈1 listing a day'],
    [140, 'kuniga ≈20 ta', '≈20 listings a day'],
]);

it('refuses a negative week', function (): void {
    FlowLine::for(-1, 'ru');
})->throws(InvalidArgumentException::class);

it('words the flow with the Mini App\'s rule and wording when bot.dev021 is on (DEV-021)', function (int $week, int $days, string $line): void {
    config(['bot.dev021' => true]);

    expect(FlowLine::for($week, 'ru', $days))->toBe($line);
})->with([
    [0, 7, '📡 За неделю таких не было — радар будет срабатывать редко'],
    [6, 7, '📡 Радар: 6 за неделю'],
    [21, 7, '📡 Радар: ≈3 в день'],
    [6, 5, '📡 Радар: ≈1 в день'],
])->todo();
