<?php

use App\Telegram\Rendering\CaptionLimiter;
use App\Telegram\Rendering\Html;

/*
 * WP-53 step 4: the caption limit counts what Telegram counts (tags stripped, entities decoded, UTF-16 units); it cuts
 * the quote first, drops it when too little is left, then cuts the summary; rows 1 and 2 are never cut.
 */

/** @return Closure(?string, ?string): string a card body around the quote and the summary */
function limiterCard(): Closure
{
    return fn (?string $quote, ?string $summary): string => implode("\n", array_filter([
        '🏠 <b>2-комн. квартира</b> · аренда',
        '💰 <b>$500</b>/мес',
        $summary === null ? null : '📝 Из объявления: '.Html::escape($summary),
        $quote === null ? null : '<blockquote expandable>'.Html::escape($quote).'</blockquote>',
    ]));
}

it('leaves a card within the limit as it is', function (): void {
    expect(CaptionLimiter::fit(limiterCard(), 'короткий & <пост>', 'выжимка', Html::CAPTION_LIMIT))
        ->toBe(limiterCard()('короткий & <пост>', 'выжимка'));
});

it('cuts a 5 000-character post inside the quote and keeps valid HTML and rows 1 and 2', function (): void {
    $html = CaptionLimiter::fit(limiterCard(), str_repeat('Сдаётся & <квартира> ', 250), 'выжимка', Html::CAPTION_LIMIT);

    expect(Html::visibleLength($html))->toBeLessThanOrEqual(Html::CAPTION_LIMIT)
        ->and(Html::visibleLength($html))->toBeGreaterThan(Html::CAPTION_LIMIT - 30)
        ->and($html)->toStartWith("🏠 <b>2-комн. квартира</b> · аренда\n💰 <b>\$500</b>/мес\n📝 Из объявления: выжимка\n<blockquote expandable>")
        ->and($html)->toEndWith('…</blockquote>')
        ->and(preg_match('/&(?!amp;|lt;|gt;)/', $html))->toBe(0)
        ->and(substr_count($html, '<blockquote'))->toBe(substr_count($html, '</blockquote>'));
});

it('counts an emoji outside the basic plane as two units', function (): void {
    expect(Html::visibleLength('🏠a'))->toBe(3)
        ->and(Html::visibleLength('<b>a&amp;b</b>'))->toBe(3);

    $html = CaptionLimiter::fit(limiterCard(), str_repeat('🏠', 600), null, Html::CAPTION_LIMIT);

    expect(Html::visibleLength($html))->toBeLessThanOrEqual(Html::CAPTION_LIMIT);
});

it('drops the quote when too little of it would be left, then cuts the summary', function (): void {
    $summary = str_repeat('выжимка ', 140);
    $html = CaptionLimiter::fit(limiterCard(), 'пост', $summary, Html::CAPTION_LIMIT);

    expect($html)->not->toContain('blockquote')
        ->and($html)->toContain('…')
        ->and(Html::visibleLength($html))->toBeLessThanOrEqual(Html::CAPTION_LIMIT)
        ->and($html)->toStartWith("🏠 <b>2-комн. квартира</b> · аренда\n💰 <b>\$500</b>/мес\n📝 Из объявления: выжимка");
});

it('uses the text limit for a text card', function (): void {
    $html = CaptionLimiter::fit(limiterCard(), str_repeat('пост ', 1200), null, Html::TEXT_LIMIT);

    expect(Html::visibleLength($html))->toBeLessThanOrEqual(Html::TEXT_LIMIT)
        ->and(Html::visibleLength($html))->toBeGreaterThan(Html::CAPTION_LIMIT);
});
