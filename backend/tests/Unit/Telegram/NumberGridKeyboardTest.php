<?php

use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Keyboards\NumberGridKeyboard;

/*
 * WP-54 step 14, unit test 6: the number buttons of the starter list (BTN-031): labels 1 … N, five per row, data
 * `k1:ln:<number in base 36>:<origin>[:<radar key>]` of WP-53's `OpenListingByNumber`, at most 64 bytes.
 */

const GRID_RADAR = '01JD8Y7Q3M2N4P5R6S7T8V9W0X';

it('lays the numbers out five per row', function (int $count, array $rows): void {
    $keyboard = NumberGridKeyboard::for(range(100001, 100000 + $count), 's', GRID_RADAR)->toArray();

    expect(array_map(static fn (array $row): int => count($row), $keyboard['inline_keyboard']))->toBe($rows)
        ->and(array_merge(...array_map(static fn (array $row): array => array_column($row, 'text'), $keyboard['inline_keyboard'])))
        ->toBe(array_map(strval(...), range(1, $count)));
})->with([
    [1, [1]],
    [5, [5]],
    [6, [5, 1]],
    [11, [5, 5, 1]],
    [30, [5, 5, 5, 5, 5, 5]],
]);

it('carries the number, the origin and the radar of each listing', function (): void {
    $buttons = NumberGridKeyboard::for([100012, 99999999], 's', GRID_RADAR)->toArray()['inline_keyboard'][0];

    expect(array_column($buttons, 'callback_data'))->toBe([
        'k1:ln:'.CallbackCodec::toBase36(100012).':s:'.GRID_RADAR,
        'k1:ln:'.CallbackCodec::toBase36(99999999).':s:'.GRID_RADAR,
    ])
        ->and(max(array_map(strlen(...), array_column($buttons, 'callback_data'))))->toBeLessThanOrEqual(64);
});

it('leaves the radar out when there is none', function (): void {
    expect(NumberGridKeyboard::for([100012], 'n', null)->toArray()['inline_keyboard'][0][0]['callback_data'])
        ->toBe('k1:ln:'.CallbackCodec::toBase36(100012).':n');
});
