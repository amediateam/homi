<?php

use App\Services\Intake\ContactScrubber;

it('takes the numbers of the post out of its text, however they are written', function (string $written): void {
    $text = ContactScrubber::scrub("2 комнаты, 500$, 54 м², 3/9. Тел: {$written}! Торг", ['+998001234567']);

    expect($text)->toContain('2 комнаты, 500$, 54 м², 3/9. Тел: ', '** *** ** 67! Торг')
        ->and(preg_replace('/\D/', '', $text))->toBe($text === null ? '' : preg_replace('/\D/', '', '2 500 54 3/9 '.(str_contains($text, '+998 **') ? '998' : '').'67'));
})->with([
    'plain' => ['+998001234567'],
    'triplets' => ['001 234 567'],
    'a line break' => ["+998 00\n123-45-67"],
    'odd separators' => ['00*123/45,67'],
    'two zeros' => ['00998 00 123 45 67'],
    'the trunk' => ['8 00 1234567'],
    'zero-width characters' => ["+998\u{200B}00\u{200B}1234\u{2060}567"],
    'keycaps' => ["0\u{FE0F}\u{20E3}0\u{FE0F}\u{20E3}1\u{FE0F}\u{20E3}2\u{FE0F}\u{20E3}3\u{FE0F}\u{20E3}4\u{FE0F}\u{20E3}5\u{FE0F}\u{20E3}6\u{FE0F}\u{20E3}7\u{FE0F}\u{20E3}"],
    'mathematical digits' => ["\u{1D7CE}\u{1D7CE}\u{1D7CF}\u{1D7D0}\u{1D7D1}\u{1D7D2}\u{1D7D3}\u{1D7D4}\u{1D7D5}"],
    'figure spaces' => ["00\u{2007}123\u{2007}45\u{2007}67"],
]);

it('leaves every other number and the text around it alone', function (): void {
    $text = "Цена 120 012 345 сум, дом 001, 👨‍👩‍👧, +998 00 765 43 21\nэтаж 3/9";

    expect(ContactScrubber::scrub($text, ['+998001234567']))->toBe($text)
        ->and(ContactScrubber::scrub(null, ['+998001234567']))->toBeNull()
        ->and(ContactScrubber::scrub('Call +1 202-555-01 23', ['+12025550123']))->toBe('Call +** *** ** 23');
});
