<?php

use App\Telegram\Rendering\BotText;
use Tests\Support\Telegram\Catalogue;

/*
 * WP-51, unit row 5 (KV-TG-008, KV-QA-007): the Russian catalogue holds all 88 texts and every button label of `04`
 * §4.1–§4.2 under keys (`tests/Fixtures/Bot/txt-keys.json`), and each key rendered with the sample parameters of
 * `texts.ru.json` — extracted mechanically from the audit and the `tb` lines — equals the legacy text, brand words
 * replaced. Ids under "decided" equal their decided wording instead (DEC-54). Created under Feature: it renders
 * through `BotText`.
 */

beforeEach(function (): void {
    config([
        'brand.bot_username' => 'homi_test_bot',
        'brand.support_username' => 'homi_support_test',
        'brand.site_url' => 'https://homi.test',
    ]);
    $this->map = Catalogue::fixture('txt-keys.json');
    $this->oracle = Catalogue::fixture('texts.ru.json');
    $this->ru = Catalogue::flat('ru');
});

it('maps the 88 text ids and the 76 button ids, none missing or extra', function (): void {
    $texts = array_map(fn (int $n): string => sprintf('TXT-BOT-%03d', $n), range(1, 88));
    $buttons = array_map(fn (int $n): string => sprintf('BTN-%03d', $n), range(1, 76));

    expect(array_keys($this->map['texts']))->toBe($texts)
        ->and(array_keys($this->map['buttons']))->toBe($buttons)
        ->and(array_keys($this->oracle['texts']))->toEqualCanonicalizing($texts)
        ->and(array_keys($this->oracle['buttons']))->toEqualCanonicalizing($buttons);
});

it('maps only keys that exist, and every key of the catalogue is mapped', function (): void {
    $mapped = array_merge(
        ...array_values($this->map['texts']),
        ...array_values($this->map['buttons']),
        ...array_values($this->map['handlers']),
    );
    $mapped = [...$mapped, ...$this->map['new']];
    $catalogueKeys = array_values(array_filter($mapped, fn (string $key): bool => ! preg_match('/^(asset|content):/', $key)));

    foreach ($catalogueKeys as $key) {
        expect(array_key_exists($key, $this->ru))->toBeTrue("{$key} is mapped but missing");
    }

    expect(array_values(array_diff(array_keys($this->ru), $catalogueKeys)))->toBe([]);
});

it('renders every text sample as the legacy text', function (): void {
    $checked = 0;

    foreach ($this->oracle['texts'] as $id => $entry) {
        foreach ($entry['samples'] ?? [] as $sample) {
            expect(Catalogue::normalise(Catalogue::render($sample['parts'], 'ru')))->toBe(Catalogue::normalise($sample['text']), $id);
            $checked++;
        }
    }

    expect($checked)->toBeGreaterThan(100);
});

it('renders every button label as the legacy label, and the decided ones in their decided wording', function (): void {
    foreach ($this->oracle['buttons'] as $id => $samples) {
        foreach ($samples as $sample) {
            if (isset($sample['spec'])) {
                expect($this->ru)->toHaveKey($sample['key']);

                continue;
            }

            $part = ['key' => $sample['key'], 'params' => $sample['params'] ?? []];
            expect(Catalogue::normalise(Catalogue::render([$part], 'ru')))->toBe(Catalogue::normalise($sample['text']), $id);
        }
    }

    expect(BotText::get('wizard.area.hint_city', ['city' => 'Фергана'], 'ru'))->toContain('«Фергана целиком»')
        ->and(BotText::get('wizard.area.hint_region', ['city' => 'Ташкентская область'], 'ru'))->toContain('«Ташкентская область целиком»')
        ->and(BotText::get('wizard.area.hint_tashkent', [], 'ru'))->toContain('«Ташкент целиком»')
        ->and(BotText::get('wizard.area.whole_city', ['city' => 'Фергана'], 'ru'))->toBe('Фергана целиком')
        ->and(BotText::get('summary.place_whole', ['city' => 'Фергана'], 'ru'))->toBe('📍 Фергана целиком')
        ->and(BotText::get('stale.alert', [], 'ru'))->toBe('Форма устарела — начните заново: /new')
        ->and(BotText::get('toasts.saved', [], 'ru'))->toBe('Сохранил ✅');
});

it('marks exactly the eight never-observed texts as specification, each with its question id in the catalogue', function (): void {
    $spec = array_filter($this->oracle['texts'], fn (array $entry): bool => isset($entry['spec']));
    $source = (string) file_get_contents(Catalogue::LANG.'/ru/bot.php');

    expect(array_keys($spec))->toBe(['TXT-BOT-038', 'TXT-BOT-047', 'TXT-BOT-071', 'TXT-BOT-081', 'TXT-BOT-084', 'TXT-BOT-086', 'TXT-BOT-087', 'TXT-BOT-088']);

    foreach ($spec as $id => $entry) {
        if ($id !== 'TXT-BOT-088') {
            expect(str_contains($source, '// spec — '.$entry['spec']))->toBeTrue($id);
        }
    }

    expect($this->map['texts']['TXT-BOT-088'])->toBe(['content:broadcast']);
});

it('keeps tags out of the catalogue', function (): void {
    foreach ($this->ru as $key => $value) {
        expect(str_contains($value, '<'))->toBeFalse($key);
    }
});

it('marks in the oracle exactly the ids txt-keys.json lists as decided, none of them with a removed label', function (): void {
    $marked = [];

    foreach ($this->oracle['texts'] as $id => $entry) {
        if (isset($entry['decided'])) {
            $marked[] = $id;
        }
    }

    foreach ($this->oracle['buttons'] as $id => $samples) {
        if (array_filter($samples, fn (array $sample): bool => isset($sample['decided'])) !== []) {
            $marked[] = $id;
        }
    }

    expect($marked)->toEqualCanonicalizing($this->map['decided'])
        ->and($this->map['decided'])->not->toBe([]);

    foreach ($this->map['decided'] as $id) {
        foreach ($this->map['texts'][$id] ?? $this->map['buttons'][$id] as $key) {
            expect(preg_match('/«(Весь|Вся|Всё) /u', $this->ru[$key]))->toBe(0, $key);
        }
    }
});
