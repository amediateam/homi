<?php

use App\Services\Sources\Data\ListingSummary;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use App\Telegram\Rendering\ListingTitleLine;

/*
 * WP-52, unit row 5: the one line naming a listing in the bot — `<title> · <district> · <price>` of a preview, in the
 * locale and currency the preview was read in — escaped for Telegram's HTML. A missing part is left out with its
 * separator. Reused by WP-53 and WP-54.
 */

/** @param  array<string, mixed>  $overrides */
function titleLineSummary(array $overrides = []): ListingSummary
{
    $summary = app(SourceManager::class)->listings('source.listings.card', SourceContext::system())->source->preview(100001, SourceContext::system());

    return new ListingSummary(...array_replace(get_object_vars($summary), $overrides));
}

it('joins title, district and price', function (): void {
    $summary = titleLineSummary(['title' => '2-комн. квартира', 'districtName' => 'Юнусабад']);

    expect(ListingTitleLine::for($summary)->toHtml())->toBe('2-комн. квартира · Юнусабад · '.$summary->price?->display);
});

it('leaves out a missing district or price', function (): void {
    expect(ListingTitleLine::for(titleLineSummary(['title' => 'Дом', 'districtName' => null, 'price' => null]))->toHtml())->toBe('Дом')
        ->and(ListingTitleLine::for(titleLineSummary(['title' => 'Дом', 'districtName' => null]))->toHtml())->not->toContain(' ·  · ');
});

it('escapes the parts for HTML', function (): void {
    expect(ListingTitleLine::for(titleLineSummary(['title' => '<b>Кв & Ко</b>', 'districtName' => 'A<B', 'price' => null]))->toHtml())
        ->toBe('&lt;b&gt;Кв &amp; Ко&lt;/b&gt; · A&lt;B');
});
