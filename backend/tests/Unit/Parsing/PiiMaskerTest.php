<?php

use App\Services\Listings\PhoneMasker;
use App\Services\Parsing\MaskedText;
use App\Services\Parsing\PiiMasker;

/*
 * WP-55, "Tests" unit row 2: the masking corpus (`tests/Fixtures/Pii/masking-corpus.json`, synthetic values only) in
 * ru, uz Latin, uz Cyrillic and en — every positive masked to its expected text, no negative changed — then the
 * numbering, the same value twice, the format characters and a text that is only a phone.
 */

/** @return array{positive: list<array{locale: string, text: string, masked: string}>, negative: list<array{locale: string, text: string}>} */
function piiCorpus(): array
{
    /** @var array{positive: list<array{locale: string, text: string, masked: string}>, negative: list<array{locale: string, text: string}>} */
    return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/Pii/masking-corpus.json'), true, flags: JSON_THROW_ON_ERROR);
}

/** The synthetic code `00` joins the masker's codes, as in `PhoneMaskerTest`, so no real operator code is needed. */
function piiMask(string $text): MaskedText
{
    return PiiMasker::mask($text, [...PhoneMasker::CODES, '00']);
}

it('holds at least 50 cases in every language of the bot', function (): void {
    $corpus = piiCorpus();
    $cases = [...$corpus['positive'], ...$corpus['negative']];

    expect(count($cases))->toBeGreaterThanOrEqual(50)
        ->and(array_values(array_unique(array_column($cases, 'locale'))))->toContain('ru', 'uz', 'uz-Cyrl', 'en')
        ->and(array_column($corpus['negative'], 'text'))->toContain('двушка в Юнусабаде до 650$', 'квартира 85 м², 3/9 этаж', 'бюджет 1 200 000 сум в месяц');
});

it('masks every positive case of the corpus', function (): void {
    foreach (piiCorpus()['positive'] as $case) {
        expect(piiMask($case['text'])->text)->toBe($case['masked'], $case['text']);
    }
});

it('leaves every negative case of the corpus unchanged', function (): void {
    foreach (piiCorpus()['negative'] as $case) {
        $masked = piiMask($case['text']);

        expect($masked->text)->toBe($case['text'])
            ->and($masked->masked())->toBeFalse();
    }
});

it('numbers the placeholders per kind in order of appearance', function (): void {
    $masked = piiMask('@homi_test_one, +998 00 765 43 21, @homi_test_two, +7 000 000 00 67, a@example.test');

    expect($masked->text)->toBe('⟦HANDLE_1⟧, ⟦PHONE_1⟧, ⟦HANDLE_2⟧, ⟦PHONE_2⟧, ⟦EMAIL_1⟧')
        ->and($masked->placeholders)->toBe(['⟦HANDLE_1⟧', '⟦HANDLE_2⟧', '⟦EMAIL_1⟧', '⟦PHONE_1⟧', '⟦PHONE_2⟧']);
});

it('gives the same phone the same placeholder whatever its written form', function (): void {
    $masked = piiMask('+998 00 765 43 21, 8 00 765-43-21, (00) 765 43 21 и 00 765 43 22');

    expect($masked->text)->toBe('⟦PHONE_1⟧, ⟦PHONE_1⟧, ⟦PHONE_1⟧ и ⟦PHONE_2⟧')
        ->and($masked->placeholders)->toBe(['⟦PHONE_1⟧', '⟦PHONE_2⟧']);
});

it('removes zero-width and other format characters before matching', function (string $text): void {
    expect(piiMask($text)->text)->toBe('тел ⟦PHONE_1⟧');
})->with([
    'zero-width space' => ["тел +998\u{200B}00 765 43 21"],
    'joiners' => ["тел +998 00\u{200C}765\u{200D}43 21"],
    'word joiner and BOM' => ["тел +998 00 765\u{2060}43\u{FEFF}21"],
    'bidi marks' => ["тел \u{200E}+998 00 765 43 21\u{200F}"],
    'soft hyphen' => ["тел +998 00\u{00AD}765 43 21"],
]);

it('masks a text that is only a phone number', function (): void {
    expect(piiMask('+998007654321')->text)->toBe('⟦PHONE_1⟧')
        ->and(piiMask('007654321')->text)->toBe('⟦PHONE_1⟧');
});

it('does not read an e-mail as a handle', function (): void {
    expect(piiMask('user@example.test')->text)->toBe('⟦EMAIL_1⟧')
        ->and(piiMask('user@example.test')->placeholders)->toBe(['⟦EMAIL_1⟧']);
});

it('masks every form of the real operator codes without the synthetic one', function (): void {
    expect(PiiMasker::mask('+998 00 765 43 21')->text)->toBe('⟦PHONE_1⟧')
        ->and(PiiMasker::mask('(00) 765 43 21')->text)->toBe('(00) 765 43 21');
});

it('strips every value and placeholder from a free text', function (): void {
    expect(PiiMasker::strip('Самарканд @homi_test_user ⟦PHONE_1⟧ t.me/homi_test x@example.test'))->toBe('Самарканд')
        ->and(PiiMasker::strip('Самарканд'))->toBe('Самарканд');
});

it('is never serialised', function (): void {
    serialize(piiMask('+998 00 765 43 21'));
})->throws(LogicException::class);
