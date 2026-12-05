<?php

use Tests\Support\Telegram\BrandWordScanner;

/*
 * WP-51, unit row 7 (DEC-40): no catalogue under `backend/lang` names the product, a bot, the support bot or a
 * domain, and none holds a `t.me/` link or an `@handle`; they come from `config/brand.php` through `:brand`, `:bot`,
 * `:support` and `:site`. The allow-list is closed and named: the values of WP-43 that render HOMI's name without the
 * bot's translator (the call page and the share message), and the words «@username», «@ники» and «@ников» of the
 * legal text of `/privacy`, which describe Telegram usernames and are not a handle.
 */

const ALLOWED_BRAND_FINDINGS = [
    'en/call:brand: HOMI brand «HOMI»',
    'ru/call:brand: HOMI brand «HOMI»',
    'uz/call:brand: HOMI brand «HOMI»',
    'en/share:untitled: HOMI brand «HOMI»',
    'ru/share:untitled: HOMI brand «HOMI»',
    'uz/share:untitled: HOMI brand «HOMI»',
    'ru/bot:privacy.text: @handle «@u»',
    'ru/bot:privacy.text: @handle «@н»',
];

it('finds no brand word, link or handle in backend/lang', function (): void {
    expect(BrandWordScanner::scan(__DIR__.'/../../../lang', ALLOWED_BRAND_FINDINGS))->toBe([]);
});

it('uses every entry of the allow-list, so a fixed value drops out of it', function (): void {
    $all = BrandWordScanner::scan(__DIR__.'/../../../lang');

    expect(array_values(array_diff(ALLOWED_BRAND_FINDINGS, $all)))->toBe([]);
});

it('reports a catalogue with brand words', function (): void {
    expect(BrandWordScanner::scan(__DIR__.'/../../Fixtures/Bot/brand-scan'))->toEqualCanonicalizing([
        'ru/sample:title: legacy brand «kvadro»',
        'ru/sample:support: legacy brand «Kvadro»',
        'ru/sample:support: @handle «@K»',
        'ru/sample:link: t.me link «t.me/»',
        'ru/sample:brand: HOMI brand «HOMI»',
    ]);
});
