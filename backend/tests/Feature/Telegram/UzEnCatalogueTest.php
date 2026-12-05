<?php

use App\Telegram\Rendering\BotText;
use Tests\Support\Telegram\Catalogue;

/*
 * WP-51, unit row 6 (KV-TG-009, Q-BOT-014): `uz` and `en` have the keys and placeholders of `ru`; Uzbek is Latin with
 * `ʻ` and `ʼ`; the glossary fixes LB-BOT-010 … LB-BOT-013 hold; captured texts equal `texts.{uz,en}.json`; and
 * `translation-status.json` says for every key whether it is captured, a draft or proofread. The trilingual profile
 * description is the one value of `uz` with Russian and an ASCII apostrophe in it: it is legacy's one text for every
 * language.
 */

beforeEach(function (): void {
    config([
        'brand.bot_username' => 'homi_test_bot',
        'brand.support_username' => 'homi_support_test',
        'brand.site_url' => 'https://homi.test',
    ]);
    $this->catalogues = ['ru' => Catalogue::flat('ru'), 'uz' => Catalogue::flat('uz'), 'en' => Catalogue::flat('en')];
});

it('has the keys and the placeholder names of ru in uz and en', function (string $locale): void {
    $ru = $this->catalogues['ru'];
    $other = $this->catalogues[$locale];

    expect(array_keys($other))->toBe(array_keys($ru));

    foreach ($ru as $key => $text) {
        expect(Catalogue::placeholders($other[$key]))->toBe(Catalogue::placeholders($text), "{$locale} {$key}");
    }
})->with(['uz', 'en']);

it('writes Uzbek in Latin script with the modifier letters only', function (): void {
    foreach ($this->catalogues['uz'] as $key => $text) {
        if ($key === 'bot.profile.description') {
            continue;
        }

        expect(preg_match("/['‘’]/u", $text))->toBe(0, $key);

        if ($key !== 'bot.buttons.lang_ru') {
            expect(preg_match('/[\x{0400}-\x{052F}]/u', $text))->toBe(0, $key);
        }
    }

    expect($this->catalogues['uz']['bot.buttons.lang_ru'])->toBe('🇷🇺 Русский');
});

it('applies the Uzbek glossary fixes', function (): void {
    $quiet = BotText::get('settings.panel.quiet', ['value' => BotText::get('settings.panel.quiet_off', [], 'uz')], 'uz');
    $all = implode("\n", $this->catalogues['uz']);

    expect($quiet)->toStartWith('🌙 Sokin soatlar: oʻch. Bu vaqtda')
        ->and($quiet)->not->toContain('oʻch..')
        ->and(BotText::get('settings.quiet.off', [], 'uz'))->toBe('oʻch.')
        ->and($all)->not->toContain('Sokinlik')
        ->and($this->catalogues['uz']['bot.settings.headers.quiet'])->toBe('🌙 Sokin soatlar')
        ->and($all)->not->toContain('Sumi')
        ->and($this->catalogues['uz']['bot.settings.currency.uzs'])->toBe('Soʻm')
        ->and($this->catalogues['en']['bot.settings.currency.uzs'])->toBe('Soʻm');
});

it('names no city in Uzbek in English', function (): void {
    foreach ($this->catalogues['en'] as $key => $text) {
        foreach (['Toshkent', 'Andijon', 'Qoʻqon', 'Fargʻona'] as $name) {
            expect(str_contains($text, $name))->toBeFalse("{$key} names {$name}");
        }
    }
});

it('reproduces the captured texts and labels', function (string $locale): void {
    $oracle = Catalogue::fixture("texts.{$locale}.json");

    foreach ($oracle['texts'] as $id => $entry) {
        foreach ($entry['samples'] as $sample) {
            expect(Catalogue::normalise(Catalogue::render($sample['parts'], $locale)))->toBe(Catalogue::normalise($sample['text']), $id);
        }
    }

    foreach ($oracle['buttons'] as $id => $samples) {
        foreach ($samples as $sample) {
            $part = ['key' => $sample['key'], 'params' => $sample['params'] ?? []];
            expect(Catalogue::normalise(Catalogue::render([$part], $locale)))->toBe(Catalogue::normalise($sample['text']), $id);
        }
    }
})->with(['uz', 'en']);

it('lists every key of uz and en in translation-status.json, captured ones only where a capture exists', function (string $locale): void {
    $status = Catalogue::fixture('translation-status.json')[$locale];
    $oracle = Catalogue::fixture("texts.{$locale}.json");
    $captured = [];

    foreach ($oracle['texts'] as $entry) {
        foreach ($entry['samples'] as $sample) {
            array_walk_recursive($sample['parts'], function (mixed $value, string|int $name) use (&$captured): void {
                if ($name === 'key') {
                    $captured[] = $value;
                }
            });
        }
    }

    foreach ($oracle['buttons'] as $samples) {
        $captured = [...$captured, ...array_column($samples, 'key')];
    }

    expect(array_keys($status))->toEqualCanonicalizing(array_keys($this->catalogues[$locale]))
        ->and(array_values(array_unique($status)))->each->toBeIn(['captured', 'draft', 'proofread'])
        ->and(array_keys(array_filter($status, fn (string $state): bool => $state === 'captured')))->toEqualCanonicalizing(array_values(array_unique($captured)));
})->with(['uz', 'en']);
