<?php

use App\Telegram\Conversations\RadarWizard\AmountParser;

/*
 * WP-54 step 6: the typed amount (BOT-043, Q-BOT-024). Legacy: one whole number of dollars, above 0 and at most the
 * limit, nothing else in the message; ASCII digits only and at most 15 of them. DEV-029 widens the formats (off).
 */

const AMOUNT_MAX = 10_000_000;

it('takes a bare whole number within (0, max]', function (string $text, int $amount): void {
    expect(AmountParser::parse($text, AMOUNT_MAX))->toBe($amount);
})->with([
    ['650', 650],
    ['85000', 85000],
    [' 700 ', 700],
    ["1\n", 1],
    ['10000000', 10_000_000],
    ['000650', 650],
]);

it('refuses everything else', function (string $text): void {
    expect(AmountParser::parse($text, AMOUNT_MAX))->toBeNull();
})->with([
    '0', '-5', '10000001', '650$', '$650', '85 000', '85k', '1,2 млн', '1.5', '6 5 0', 'шестьсот', '', ' ',
    '١٢٣', '６５０', '650 долларов', '9999999999999999999999', '1e5', '0x10', '+650',
]);

it('reads the DEV-029 formats only with the flag', function (string $text, int $amount): void {
    expect(AmountParser::parse($text, AMOUNT_MAX, extended: true))->toBe($amount)
        ->and(AmountParser::parse($text, AMOUNT_MAX))->toBeNull();
})->with([
    ['650$', 650],
    ['$650', 650],
    ['85 000', 85000],
    ['85k', 85000],
    ['85 к', 85000],
    ['1,2 млн', 1_200_000],
    ['1.2m', 1_200_000],
]);

it('keeps the limit and the refusals under DEV-029', function (string $text): void {
    expect(AmountParser::parse($text, AMOUNT_MAX, extended: true))->toBeNull();
})->with(['11 млн', '0k', 'шестьсот', '85 00', '1.2.3k', '6$50', '$6$50', '650$$']);
