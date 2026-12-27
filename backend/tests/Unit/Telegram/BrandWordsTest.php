<?php

use Tests\Support\Telegram\BrandWordScanner;

/*
 * WP-51, unit row 7 (DEC-40): no catalogue under `backend/lang` names the product, a bot, the support bot or a
 * domain, and none holds a `t.me/` link or an `@handle`; they come from `config/brand.php` through `:brand`, `:bot`,
 * `:support` and `:site`. The allow-list is closed and named: the values of WP-43 that render HOMI's name without the
 * bot's translator (the call page and the share message), and the words «@username» of the legal text of `/privacy`
 * and «@ники» of its language-model sentence (WP-56), each named whole, which describe Telegram usernames and are not a
 * handle.
 */

const ALLOWED_BRAND_FINDINGS = [
    'en/call:brand: HOMI brand «HOMI»',
    'ru/call:brand: HOMI brand «HOMI»',
    'uz/call:brand: HOMI brand «HOMI»',
    'en/share:untitled: HOMI brand «HOMI»',
    'ru/share:untitled: HOMI brand «HOMI»',
    'uz/share:untitled: HOMI brand «HOMI»',
    'ru/bot:privacy.text: @handle «@username»',
    'ru/bot:privacy.llm: @handle «@ники»',
    // WP-107: the author's @username that HOMI stores of a channel listing.
    'en/bot:privacy.text: @handle «@username»',
    'ru/bot:privacy.text: @handle «@ник»',
    'uz/bot:privacy.text: @handle «@username»',
];

it('finds no brand word, link or handle in backend/lang', function (): void {
    expect(BrandWordScanner::scan(__DIR__.'/../../../lang', ALLOWED_BRAND_FINDINGS))->toBe([]);
});

it('uses every entry of the allow-list, so a fixed value drops out of it', function (): void {
    $all = BrandWordScanner::scan(__DIR__.'/../../../lang');

    expect(array_values(array_diff(ALLOWED_BRAND_FINDINGS, $all)))->toBe([]);
});

it('reports a catalogue with brand words, links, handles, foreign addresses and domains', function (): void {
    expect(BrandWordScanner::scan(__DIR__.'/../../Fixtures/Bot/brand-scan'))->toEqualCanonicalizing([
        'ru/sample:title: legacy brand «kvadro»',
        'ru/sample:cyrillic: legacy brand «Квадро»',
        'ru/sample:support: legacy brand «Kvadro»',
        'ru/sample:support: @handle «@KvadroExampleBot»',
        'ru/sample:link: t.me link «t.me/»',
        'ru/sample:link: address «https://t.me/x»',
        'ru/sample:brand: HOMI brand «HOMI»',
        'ru/sample:address: address «https://example.org/rules»',
        'ru/sample:domain: domain «example.uz»',
    ]);
});

it('lets an address on a HOMI host through, but not a look-alike', function (): void {
    $directory = sys_get_temp_dir().'/brand-scan-'.bin2hex(random_bytes(4));
    mkdir($directory.'/ru', 0777, true);
    file_put_contents($directory.'/ru/hosts.php', "<?php return ['a' => 'См. https://app.homi.test/x', 'b' => 'https://homi.test.evil.example/x'];");

    try {
        expect(BrandWordScanner::scan($directory))->toEqualCanonicalizing([
            'ru/hosts:a: HOMI brand «homi»',
            'ru/hosts:b: HOMI brand «homi»',
            'ru/hosts:b: address «https://homi.test.evil.example/x»',
        ]);
    } finally {
        unlink($directory.'/ru/hosts.php');
        rmdir($directory.'/ru');
        rmdir($directory);
    }
});
