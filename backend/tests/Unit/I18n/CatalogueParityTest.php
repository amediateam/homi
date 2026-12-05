<?php

use Tests\Support\Telegram\Catalogue;

/*
 * WP-51, unit row 8 (KV-QA-007): every catalogue file of `lang/ru` exists in `lang/uz` and `lang/en` with the same
 * keys, so a text is never missing in one language. Pure PHP: the files are read directly.
 */

it('has every file of ru in uz and en with the same keys', function (): void {
    $files = array_map(fn (string $path): string => basename($path, '.php'), glob(Catalogue::LANG.'/ru/*.php') ?: []);

    expect($files)->toContain('bot');

    foreach (['uz', 'en'] as $locale) {
        expect(array_map(fn (string $path): string => basename($path, '.php'), glob(Catalogue::LANG."/{$locale}/*.php") ?: []))->toEqualCanonicalizing($files);

        foreach ($files as $file) {
            expect(array_keys(Catalogue::flat($locale, $file)))->toBe(array_keys(Catalogue::flat('ru', $file)), "{$locale}/{$file}");
        }
    }
});
