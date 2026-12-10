<?php

use Illuminate\Translation\MessageSelector;
use Tests\Support\Telegram\Catalogue;

/*
 * WP-51, unit row 8: every counted bot text has three Russian forms (one, few, many), one Uzbek form and two English
 * forms, and the Russian form chosen for each count reads right: 1, 21, 101 → one; 2, 22 → few; 5, 11, 12, 14, 25,
 * 111 → many.
 */

dataset('counts', [
    [1, 0], [2, 1], [5, 2], [11, 2], [12, 2], [14, 2], [21, 0], [22, 1], [25, 2], [101, 0], [111, 2],
]);

/** @return array<string, string> */
function russianPluralTexts(): array
{
    return array_filter(Catalogue::flat('ru'), fn (string $text): bool => str_contains($text, '|'));
}

it('has counted texts with three Russian, one Uzbek and two English forms', function (): void {
    $plurals = russianPluralTexts();
    $uz = Catalogue::flat('uz');
    $en = Catalogue::flat('en');

    expect(array_keys($plurals))->toEqualCanonicalizing(['bot.review.flow.per_day', 'bot.review.flow.per_week', 'bot.review.almost_nothing', 'bot.subs.resumed_found']);

    foreach ($plurals as $key => $text) {
        expect(explode('|', $text))->toHaveCount(3)
            ->and(explode('|', $uz[$key]))->toHaveCount(1)
            ->and(explode('|', $en[$key]))->toHaveCount(2);

        foreach ([...explode('|', $text), $uz[$key], ...explode('|', $en[$key])] as $form) {
            expect($form)->toContain(':count');
        }
    }
});

it('chooses the Russian form of each count', function (int $count, int $form): void {
    foreach (russianPluralTexts() as $key => $text) {
        expect((new MessageSelector)->choose($text, $count, 'ru'))->toBe(explode('|', $text)[$form], $key);
    }

    $words = ['объявление', 'объявления', 'объявлений'];
    expect((new MessageSelector)->choose(russianPluralTexts()['bot.review.flow.per_week'], $count, 'ru'))->toContain(':count '.$words[$form].' за неделю');
})->with('counts');
