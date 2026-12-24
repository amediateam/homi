<?php

use App\Services\Sources\Data\ListingSummary;
use App\Telegram\Rendering\Html;
use App\Telegram\Rendering\StarterListRenderer;
use Tests\Support\ListingArrays;
use Tests\TestCase;

/*
 * WP-54 step 14: the text of the starter list (TXT-BOT-035). A row names the listing as the legacy sample does —
 * `2-комн. квартира · Юнусабад · $700 · @<канал> · 30.10 17:00`, the title without the area the source appends — and
 * the list is sent past the responder's cut (a direct `sendMessage` with the number grid), so it keeps itself within
 * Telegram's 4 096 units: each part of a row is cut with `…`, whatever the source sends.
 */

uses(TestCase::class);

it('names a listing by its title without the area, as the legacy sample', function (): void {
    $html = StarterListRenderer::render([ListingSummary::fromArray(ListingArrays::preview())], 'ru')->toHtml();

    expect($html)->toContain("\n1. 2-комн. квартира · Юнусабадский · $600 · @stub_channel_a · 13.11 13:10\n")
        ->not->toContain('54 м²');
});

it('keeps a list of twenty long rows within 4 096 units, each title cut to 80 characters with an ellipsis', function (): void {
    $long = str_repeat('Очень <длинный> & заголовок ', 20);
    $items = array_map(static fn (int $i): ListingSummary => ListingSummary::fromArray(ListingArrays::preview([
        'number' => 100000 + $i,
        'title' => $long,
        'district' => ['code' => 'yunusobod', 'name' => str_repeat('Юнусабад ', 20)],
        'price' => ['display' => str_repeat('$600 ', 20), 'period' => '/мес', 'alt' => null, 'notes' => [], 'usd' => 600, 'kind' => null],
        'source_ref' => ['channel' => str_repeat('c', 64), 'post_id' => 4812],
        'posted' => ['label' => 'Опубликовано', 'when' => str_repeat('вчера ', 20), 'at' => null],
    ])), range(1, 20));

    $html = StarterListRenderer::render($items, 'ru')->toHtml();
    $rows = array_values(array_filter(explode("\n", $html), static fn (string $line): bool => preg_match('/^\d+\. /u', $line) === 1));

    expect(Html::visibleLength($html))->toBeLessThanOrEqual(4096)
        ->and($rows)->toHaveCount(20)
        ->and($rows[19])->toStartWith('20. '.Html::escape(rtrim(mb_substr($long, 0, 79))).'…')
        ->and($html)->toEndWith('Нажмите номер, чтобы открыть карточку.')
        ->not->toContain('<длинный>');
});

it('counts an emoji as the two units Telegram counts: twenty rows of emoji stay whole in one message, none cut in half', function (): void {
    $items = array_map(static fn (int $i): ListingSummary => ListingSummary::fromArray(ListingArrays::preview([
        'number' => 100000 + $i,
        'title' => str_repeat('🏠', 200),
        'district' => ['code' => 'yunusobod', 'name' => str_repeat('🌳', 200)],
        'price' => ['display' => str_repeat('💰', 200), 'period' => '/мес', 'alt' => null, 'notes' => [], 'usd' => 600, 'kind' => null],
        'source_ref' => ['channel' => str_repeat('c', 64), 'post_id' => 4812],
    ])), range(1, 20));

    $html = StarterListRenderer::render($items, 'ru')->toHtml();
    $rows = array_values(array_filter(explode("\n", $html), static fn (string $line): bool => preg_match('/^\d+\. /u', $line) === 1));

    expect(StarterListRenderer::fits($items, 'ru'))->toBeTrue()
        ->and(intdiv(strlen(mb_convert_encoding(html_entity_decode(strip_tags($html)), 'UTF-16LE', 'UTF-8')), 2))->toBeLessThanOrEqual(4096)
        ->and(mb_check_encoding($html, 'UTF-8'))->toBeTrue()
        ->and($rows)->toHaveCount(20)
        ->and($rows[19])->toStartWith('20. '.str_repeat('🏠', 39).'… · '.str_repeat('🌳', 15).'… · '.str_repeat('💰', 9).'… · @')
        ->and($html)->toEndWith('Нажмите номер, чтобы открыть карточку.');
});

it('leaves a title of exactly 80 units whole', function (): void {
    $title = str_repeat('🏠', 40);

    $html = StarterListRenderer::render([ListingSummary::fromArray(ListingArrays::preview(['title' => $title]))], 'ru')->toHtml();

    expect($html)->toContain('1. '.$title.' · Юнусабадский');
});
