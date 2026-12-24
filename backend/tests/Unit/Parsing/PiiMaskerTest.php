<?php

use App\Services\Listings\PhoneMasker;
use App\Services\Parsing\MaskedText;
use App\Services\Parsing\PiiMasker;

/*
 * WP-55, "Tests" unit row 2: the masking corpus (`tests/Fixtures/Pii/masking-corpus.json`, synthetic values only) in
 * ru, uz Latin, uz Cyrillic and en — every positive masked to its expected text, no negative changed — then the
 * numbering, the same value twice, the format characters and a text that is only a phone.
 */

/** @return array{positive: list<array{locale: string, text: string, masked: string}>, negative: list<array{locale: string, text: string, masked?: string}>} */
function piiCorpus(): array
{
    /** @var array{positive: list<array{locale: string, text: string, masked: string}>, negative: list<array{locale: string, text: string, masked?: string}>} */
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
        ->and(array_column($corpus['negative'], 'text'))->toContain('двушка в Юнусабаде до 650$', 'квартира 85 м², 3/9 этаж', 'бюджет 1 200 000 сум в месяц', '650$', '85 м²', '1 200 000 сум', "5 000 000 so'm", '$1 200 000', 'до 600$', '2-3 комнаты', '4 этаж')
        ->and(array_column($corpus['positive'], 'text'))->toContain('звоните 90 123 40 00', '8 916 123 45 67', '(371) 233-45-67', '78 150 12 34', 'тг@ivan_realtor', 't . me/ivan_realtor', 'tg://user?id=123456789', 'ivan-@mail.ru', '9O 123 45 67', '＠ivan_realtor', '8600  1234  5678  9012');
});

it('masks every positive case of the corpus', function (): void {
    foreach (piiCorpus()['positive'] as $case) {
        expect(piiMask($case['text'])->text)->toBe($case['masked'], $case['text']);
    }
});

it('leaves every negative case of the corpus unmasked, changed at most by the normalisation', function (): void {
    foreach (piiCorpus()['negative'] as $case) {
        $masked = piiMask($case['text']);

        expect($masked->text)->toBe($case['masked'] ?? $case['text'], $case['text'])
            ->and($masked->masked())->toBeFalse();
    }
});

it('numbers the placeholders per kind in order of appearance', function (): void {
    $masked = piiMask('@homi_test_one, +998 00 765 43 21, @homi_test_two, +7 000 000 00 67, a@example.test');

    expect($masked->text)->toBe('⟦HANDLE_1⟧, ⟦PHONE_1⟧, ⟦HANDLE_2⟧, ⟦PHONE_2⟧, ⟦EMAIL_1⟧')
        ->and($masked->placeholders)->toBe(['⟦EMAIL_1⟧', '⟦HANDLE_1⟧', '⟦HANDLE_2⟧', '⟦PHONE_1⟧', '⟦PHONE_2⟧']);
});

it('gives the same phone the same placeholder whatever its written form', function (): void {
    $masked = piiMask('+998 00 765 43 21, +998/00/765/43/21, 8 00 765-43-21, (00) 765 43 21 и 00 765 43 22');

    expect($masked->text)->toBe('⟦PHONE_1⟧, ⟦PHONE_1⟧, ⟦PHONE_1⟧, ⟦PHONE_1⟧ и ⟦PHONE_2⟧')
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

it('masks every form of the real operator codes, and a number of an unknown code by the digit-run rule', function (): void {
    expect(PiiMasker::mask('+998 00 765 43 21')->text)->toBe('⟦PHONE_1⟧')
        ->and(PiiMasker::mask('(00) 765 43 21')->text)->toBe('(⟦PHONE_1⟧');
});

it('masks any run of seven or more digits with only separators between them, unless a currency follows or $ precedes it', function (string $text, string $masked): void {
    expect(PiiMasker::mask($text)->text)->toBe($masked);
})->with([
    'spaced digits' => ['номер 1 2 3 4 5 6 7 8', 'номер ⟦PHONE_1⟧'],
    'slashes and commas' => ['00/765/43/21 или 00,765,43,21', '⟦PHONE_1⟧ или ⟦PHONE_1⟧'],
    'a line break' => ["00\n765 43 21", '⟦PHONE_1⟧'],
    'ideographic and en spaces' => ["00\u{3000}765\u{2002}43\u{00A0}21", '⟦PHONE_1⟧'],
    'six digits stay' => ['код 123 456', 'код 123 456'],
    'an amount in sums' => ['до 12 000 000 сум', 'до 12 000 000 сум'],
    'an amount in so\'m' => ["5 000 000 so\u{2019}m", "5 000 000 so\u{2019}m"],
    'an amount in dollars' => ['$1 200 000 000', '$1 200 000 000'],
    'a dollar sign after' => ['1 200 000$', '1 200 000$'],
    'an amount in UZS' => ['1 200 000 UZS', '1 200 000 UZS'],
    'a currency code outside the list' => ['1 200 000 RUB', '⟦PHONE_1⟧ RUB'],
    'a currency further away' => ['1 234 567 в месяц, сум', '⟦PHONE_1⟧ в месяц, сум'],
]);

it('normalises lookalike digits, marks and @ before matching', function (string $text): void {
    expect(PiiMasker::mask($text)->text)->toBe('тел ⟦PHONE_1⟧');
})->with([
    'keycaps' => ["тел 1\u{FE0F}\u{20E3}2\u{FE0F}\u{20E3}3\u{FE0F}\u{20E3}4\u{FE0F}\u{20E3}5\u{FE0F}\u{20E3}6\u{FE0F}\u{20E3}7\u{FE0F}\u{20E3}"],
    'Arabic-Indic digits' => ["тел \u{0661}\u{0662}\u{0663}\u{0664}\u{0665}\u{0666}\u{0667}"],
    'Devanagari digits' => ["тел \u{0967}\u{0968}\u{0969}\u{096A}\u{096B}\u{096C}\u{096D}"],
    'mathematical bold digits' => ['тел 𝟏𝟐𝟑𝟒𝟓𝟔𝟕'],
    'circled digits' => ['тел ①②③④⑤⑥⑦'],
    'a Latin O between digits' => ['тел 1O2 345 67'],
    'a Cyrillic о between digits' => ['тел 1о2 345 67'],
    'combining marks on digits' => ["тел 1\u{0301}2\u{0301}3\u{0301}4567"],
]);

it('reads a handle right after letters or a dot, and never inside an e-mail', function (): void {
    expect(piiMask('тг@homi_test_user и тг.@homi_test_two, почта homi.test-@example.test')->text)->toBe('тг⟦HANDLE_1⟧ и тг.⟦HANDLE_2⟧, почта ⟦EMAIL_1⟧')
        ->and(piiMask('＠homi_test_user ﹫homi_test_user')->text)->toBe('⟦HANDLE_1⟧ ⟦HANDLE_1⟧');
});

it('masks every scheme and the bare domains of the TLD list, a spaced dot only with a path', function (string $text, string $masked): void {
    expect(piiMask($text)->text)->toBe($masked);
})->with([
    'tg scheme' => ['tg://resolve?domain=homi_test', '⟦LINK_1⟧'],
    'an upper-case scheme' => ['HTTPS://example.test/x', '⟦LINK_1⟧'],
    'a bare domain with a path' => ['смотри instagram.com/homi.test', 'смотри ⟦LINK_1⟧'],
    'a bare domain' => ['сайт homi-test.uz', 'сайт ⟦LINK_1⟧'],
    'a Cyrillic TLD' => ['сайт хоми.рф', 'сайт ⟦LINK_1⟧'],
    'a spaced dot with a path' => ['t . me/homi_test', '⟦LINK_1⟧'],
    'a spaced dot without a path is a sentence' => ['Kerak. Uz tilida', 'Kerak. Uz tilida'],
    'an unknown TLD' => ['файл report.pdf', 'файл report.pdf'],
]);

it('strips every value and placeholder from a free text', function (): void {
    expect(PiiMasker::strip('Самарканд @homi_test_user ⟦PHONE_1⟧ t.me/homi_test x@example.test'))->toBe('Самарканд')
        ->and(PiiMasker::strip('Самарканд'))->toBe('Самарканд');
});

it('is never serialised', function (): void {
    serialize(piiMask('+998 00 765 43 21'));
})->throws(LogicException::class);

/*
 * `forReader()`: a seeker's request as the owner reads it (DEC-52). No number, link, e-mail or handle gets through in any
 * spelling, an ordinary sentence stays letter for letter, and a masked text masks to itself.
 */

/** @return array<string, array{0: string, 1: string}> the text of a request and what the owner reads */
function readerHiddenTexts(): array
{
    return [
        'plain digits' => ['Мой номер 90 123 45 67, жду', 'Мой номер +998 ** *** ** 67, жду'],
        'bold digits' => ['Мой номер 𝟵𝟬 𝟭𝟮𝟯 𝟰𝟱 𝟲𝟳, жду', 'Мой номер +998 ** *** ** 67, жду'],
        'Arabic-Indic digits' => ['Мой номер ٩٠ ١٢٣ ٤٥ ٦٧, жду', 'Мой номер +998 ** *** ** 67, жду'],
        'a Latin O for a zero' => ['Мой номер 9O 123 45 67, жду', 'Мой номер +998 ** *** ** 67, жду'],
        'an underscore before a domain' => ['пишите _instagram.com/x', 'пишите _***'],
        'a hyphen before a domain' => ['пишите -instagram.com/x', 'пишите -***'],
        'an at sign before a domain' => ['пишите @instagram.com/x', 'пишите @***'],
        'an underscore before www' => ['пишите _www.site.xyz/x', 'пишите _***'],
        'a name before the domain, with a path' => ['пишите a@instagram.com/x', 'пишите ***'],
        'a handle' => ['мой @homi_test_user', 'мой ***'],
        'a handle set apart' => ['мой @ homi_test_user', 'мой ***'],
        'a doubled at sign' => ['мой @@homi_test_user', 'мой ***'],
        'a fullwidth at sign' => ['мой ＠homi_test_user', 'мой ***'],
        'a Telegram link' => ['мой t.me/homi_test_user', 'мой ***'],
        'a link with a scheme' => ['мой https://example.test/x', 'мой ***'],
        'a bare domain' => ['сайт homi-test.uz', 'сайт ***'],
        'an e-mail' => ['почта homi.test@example.test', 'почта ***'],
        'a space before the at sign of an e-mail' => ['почта homi.test @example.test', 'почта ***'],
        'spaces on both sides of it' => ['почта homi.test @ example.test', 'почта ***'],
        'digits on lines of their own' => ["тел\n90\n123\n45\n67", "тел\n+998 ** *** ** 67"],
        'slashes' => ['тел 90/123/45/67', 'тел +998 ** *** ** 67'],
        'commas' => ['тел 90, 123, 45, 67', 'тел +998 ** *** ** 67'],
        'colons' => ['тел 90:123:45:67', 'тел +998 ** *** ** 67'],
        'middle dots' => ['тел 90·123·45·67', 'тел +998 ** *** ** 67'],
        'wide gaps' => ['тел 90    123    45    67', 'тел +998 ** *** ** 67'],
        'three threes' => ['тел 901 234 567', 'тел +998 ** *** ** 67'],
        'four and five' => ['тел 9012 34567', 'тел +998 ** *** ** 67'],
        'an odd grouping' => ['тел 90 12 345 67', 'тел +998 ** *** ** 67'],
        'single digits' => ['тел 9 0 1 2 3 4 5 6 7', 'тел +998 ** *** ** 67'],
        'the country code without a plus' => ['тел 998 901 234 567', 'тел +998 ** *** ** 67'],
        'another country without a plus' => ['тел 79161234567', 'тел +** *** ** 67'],
        'a number that ends in 000' => ['тел 90 123 40 00', 'тел +998 ** *** ** 00'],
        'nine digits in a row that end in 000' => ['тел 901234000', 'тел +998 ** *** ** 00'],
        'a plus before Arabic-Indic digits' => ['тел +٩٩٨ ٩٠ ١٢٣ ٤٥ ٦٧', 'тел +998 ** *** ** 67'],
        'two numbers in a row' => ['90/123/45/67, 91/234/56/78', '+998 ** *** ** 67, +998 ** *** ** 78'],
        'a short link' => ['вот bit.ly/homitest', 'вот ***'],
        'a profile page' => ['вот taplink.cc/homi_test_user', 'вот ***'],
        'a newer ending' => ['вот homi-test.pro', 'вот ***'],
        'a punycode ending' => ['вот homi-test.xn--p1ai', 'вот ***'],
        'a Cyrillic t.me' => ['вот т.ме/homi_test_user', 'вот ***'],
        'one Cyrillic letter in t.me' => ['вот t.мe/homi_test_user', 'вот ***'],
        'an ideographic full stop' => ['вот t。me/homi_test_user', 'вот ***'],
        'a mark behind a domain' => ['вот homi-test.uz_ и homi-test.uz-', 'вот ***_ и ***-'],
        'a capitalised ending with a path' => ['вот t.Me/homi_test_user', 'вот ***'],
        'a price in dollars, then a number' => ['Снимем за 600$ 79161234567', 'Снимем за 600$ +** *** ** 67'],
        'a price in dollars, then three threes' => ['Бюджет 500$ 901 234 567', 'Бюджет 500$ +998 ** *** ** 67'],
        'a number, a dash and a price' => ['Мой номер 79161234567 - 500$ бюджет', 'Мой номер +** *** ** 67 - 500$ бюджет'],
        'a number, then a price behind its sign' => ['Ватсап 79161234567 $600 максимум', 'Ватсап +** *** ** 67 $600 максимум'],
        'a number, then a price on the next line' => ["Тел 901 234 567\n\$500 бюджет", "Тел +998 ** *** ** 67\n\$500 бюджет"],
        'slashes and a currency sign' => ['90/123/45/67$', '+998 ** *** ** 67$'],
        'another country and a currency sign' => ['79161234567$', '+** *** ** 67$'],
        'a price without a sign, then a number' => ['Снимем за 600, 79161234567', 'Снимем за 600, +** *** ** 67'],
        'a number, a comma and a price' => ['Мой номер 79161234567, 500$ бюджет', 'Мой номер +** *** ** 67, 500$ бюджет'],
        'a 7, three and seven' => ['Мой ватсап 7 916 1234567', 'Мой ватсап +** *** ** 67'],
        'a 7, a code in brackets, three and four' => ['Ватсап 7 (916) 123-4567', 'Ватсап +** *** ** 67'],
        'a 7, three, three and four' => ['тел 7 916 123 4567', 'тел +** *** ** 67'],
        'a 7, three and seven with hyphens' => ['тел 7-916-1234567', 'тел +** *** ** 67'],
        'a 7, three, four and three' => ['тел 7 916 1234 567', 'тел +** *** ** 67'],
        'a 7 and a group that ends in 00' => ['тел 7 701 500 10 20', 'тел +** *** ** 20'],
        'a 7 and round groups' => ['тел 7 916 200 30 40', 'тел +** *** ** 40'],
        'two, three and four that end in 000' => ['тел 71 200 1000', 'тел +998 ** *** ** 00'],
        'a code in brackets, ending in 000' => ['тел (71) 200-1000', 'тел (+998 ** *** ** 00'],
        'four zeros at the end' => ['тел 78 150 0000', 'тел +998 ** *** ** 00'],
        'a hyphen before the last four, ending in 000' => ['тел 90 123-4000', 'тел +998 ** *** ** 00'],
        'a round group and four zeros' => ['тел 99 500 0000', 'тел +998 ** *** ** 00'],
        'two and seven that end in 000' => ['тел 90 1234000', 'тел +998 ** *** ** 00'],
        'an 8, two, three and four that end in 000' => ['тел 8 90 123 4000', 'тел +998 ** *** ** 00'],
        'an 8, two and seven that end in 000' => ['тел 8 90 1234000', 'тел +998 ** *** ** 00'],
        'a number, then a price and dates' => ['Мой номер 901234567, 650 10-15 января', 'Мой номер +998 ** *** ** 67, 650 10-15 января'],
        'a spaced number, then a price and days' => ['Тел. 90 123 45 67, 650 25-30 дней', 'Тел. +998 ** *** ** 67, 650 25-30 дней'],
        'a chain with slashes' => ['90/123/45/90/123/45/67', '+998 ** *** ** +998 ** *** ** 67'],
        'a chain with commas' => ['90, 123, 45, 90, 123, 45, 67', '+998 ** *** ** +998 ** *** ** 67'],
        'a bold label and mixed separators' => ['**Тел:** 90/123 45 67', '**Тел:** +998 ** *** ** 67'],
        'a bold label, a comma and spaces' => ['**Raqam:** 97, 777-70-71', '**Raqam:** +998 ** *** ** 71'],
        'typed stars before a number' => ['+998 ** *** ** 90, 123 45 67', '+998 ** *** ** +998 ** *** ** 67'],
        'a number, then a name like a currency' => ['Тел 901 234 567 Somon', 'Тел +998 ** *** ** 67 Somon'],
        'a number, then a word like a currency' => ['9161234567 somsaxona yonida', '+** *** ** 67 somsaxona yonida'],
        'a 7, a round group and days with one separator' => ['тел 7 701 500 10 20 вечером', 'тел +** *** ** 20 вечером'],
        'a capitalised .Com' => ['Мой сайт Ivanov.Com', 'Мой сайт ***'],
        'a capitalised .Uz' => ['Сайт Ivanov.Uz', 'Сайт ***'],
        'a capitalised t.me address' => ['Наш канал Homi_test.T.Me', 'Наш канал Homi_***'],
        'an 8, three, three and four' => ['тел 8 916 123 4567', 'тел +** *** ** 67'],
        'an 8, three and seven' => ['тел 8 916 1234567', 'тел +** *** ** 67'],
        'a 7, three, three, two and two' => ['тел 7 916 123 45 67', 'тел +** *** ** 67'],
        'a 7 and a group that ends in 01' => ['тел 7 701 501 10 20', 'тел +** *** ** 20'],
        'two, three and four' => ['тел 71 200 1001', 'тел +998 ** *** ** 01'],
        'two and seven' => ['тел 90 1234001', 'тел +998 ** *** ** 01'],
        'a round group, ending in 000' => ['тел 71 200 10 00', 'тел +998 ** *** ** 00'],
        'three and three twos' => ['тел 901-23-11-55', 'тел +998 ** *** ** 55'],
        'three and three twos with spaces' => ['тел 901 23 11 25', 'тел +998 ** *** ** 25'],
        'a domain in capitals' => ['сайт IVANOV.UZ', 'сайт ***'],
        'a tail like a date with hyphens' => ['тел 901-23-11-25', 'тел +998 ** *** ** 25'],
        'a tail like a date with dots' => ['тел 901.23.11.25', 'тел +998 ** *** ** 25'],
    ];
}

/** @return array<string, array{0: string}> what seekers write about a flat, with every kind of number in it */
function readerOrdinaryTexts(): array
{
    return [
        'ru: a price in dollars' => ['Готовы платить $650-700 или 600$/мес.'],
        'ru: a price in sums' => ['Бюджет 3 500 000 сум, предоплата 1 200 000 сум'],
        'ru: an area and a floor' => ['Нужна квартира 54.5 м², этаж 3/9'],
        'ru: a date and a time' => ['Заедем 01.12.2026 или 15 января, после 18:30'],
        'ru: a house number' => ['Мы сейчас на Чиланзаре, д. 45/2, кв. 17.'],
        'ru: two sentences' => ['Нас двое. Без животных, оба работаем.'],
        'uz: a price' => ["Oyiga 3 500 000 so'm to'laymiz, 2 oy oldindan"],
        'uz: an area and a floor' => ['54.5 m² kvartira, 3/9 qavat kerak. Uz tilida gaplashamiz'],
        'uz: a date and a house number' => ["15 yanvardan ko'chamiz, hozir 12-uy, 45-xonadonda turamiz"],
        'en: a price and an area' => ['We can pay $650 a month for 54.5 m², floor 3/9'],
        'en: a date and a house number' => ['We move in on 01.12.2026, now at 45/2 Bunyodkor street, flat 17.'],
        'en: people' => ['A family of 4, no pets. Can we visit on Monday?'],
        'ru: a price in millions without a currency' => ['Бюджет 450 000 000, торг'],
        'ru: a price in a row with its currency' => ['Бюджет 450000000 сум'],
        'ru: a price range in a row with its currency' => ['Бюджет 450000000-500000000 сум'],
        'ru: a price, then rooms' => ['Бюджет 700-1000, 2-3 комнаты'],
        'ru: a price, then a floor' => ['Цена 5 500 000, 5/9 этаж'],
        'ru: a price, then dates' => ['Бюджет 8 500 000, 20-25 января'],
        'ru: a bare price range' => ['От 5000-10000, можно 500-550-600'],
        'ru: an area, a price and dates' => ['Площадь 90-100, 10-15 января; или 55, 650, 10-15 января'],
        'ru: a period' => ['Можно с 01.01.2027 по 31.12.2027? С 20 12 2026 3 человека'],
        'ru: a range of days and a time' => ['Приедем 15-20.12.2026, 3 чел, 14:30 или 18:00'],
        'ru: years and a price' => ['Ищем на 2027 10 500 000 в год'],
        'ru: ages' => ['Нам 33, 35, 7, 12, 14 лет'],
        'ru: an at sign before a price' => ['цена @ 500 usd'],
        'en: sentences without a space' => ['I am a student.By the way I have no pets'],
        'uz: sentences without a space' => ['Kvartira kerak.Me'],
        'uz: a price up to a sum' => ["Бюджет 850000000 so'mgacha"],
        'uz: a price from a sum' => ["Бюджет 850000000 so'mdan"],
        'uz: a price up to a sum in Cyrillic' => ['Бюджет 850000000 сўмгача'],
        'uz: a price in a row with its currency' => ["Бюджет 850000000 so'm"],
        'uz: a grouped price up to a sum' => ["Бюджет 850 000 000 so'mgacha"],
        'ru: a grouped price in roubles' => ['Бюджет 450 000 000 рублей'],
        'uz: a price up to a sum, the word in Russian' => ['Бюджет 450000000 сумгача'],
        'uz: a price from a sum without the apostrophe' => ['Byudjet 450000000 sumdan'],
        'uz: rooms, an area and a rent' => ['2 xona 50 3500000'],
        'ru: a room, an area and a rent' => ['Комната 50 3500000'],
        'uz: a district and a rent' => ['Chilonzor 7 500 6000000'],
        'ru: a floor, a price range and days' => ['Этаж 7, 400-500 10-15 января'],
        'uz: a district, a price range and days' => ['Chilonzor-8, 300-400 15-20 yanvarda'],
        'ru: a price in a misspelt currency' => ['Бюджет 450000000 сумм'],
        'ru: a price in roubles' => ['Бюджет 450000000 рублей'],
        'ru: a price and its currency in brackets' => ['Бюджет 450000000 (сум)'],
        'ru: eleven digits in sums' => ['Цена 78000000000 сум'],
        'ru: three threes in sums' => ['Цена 905 500 500 сум'],
        'ru: a price range in millions' => ['Цена 450000000-500 млн'],
        'ru: an area and a price range' => ['Площадь 55, 650-1200'],
        'ru: a price, then dates without a comma' => ['Бюджет 7 500 000 10-15 января'],
        'ru: a price that ends in 500, then dates' => ['Бюджет 7 200 500, 20-25 января'],
        'ru: a price of three digits, then dates' => ['Бюджет 650 10-15 января'],
        'ru: ranges of dates' => ['С 20.12-25.12.2026 или 1.12.2026-5.12.2026'],
        'ru: a city and a sentence without a space' => ['Живём в Tashkent.By the way'],
    ];
}

it('hides every number, link, e-mail and handle from the reader of a request', function (string $text, string $shown): void {
    expect(PiiMasker::forReader($text))->toBe($shown);
})->with(readerHiddenTexts());

it('leaves an ordinary request letter for letter', function (string $text): void {
    expect(PiiMasker::forReader($text))->toBe($text);
})->with(readerOrdinaryTexts());

it('masks a masked request to itself', function (string $text): void {
    $shown = PiiMasker::forReader($text);

    expect(PiiMasker::forReader($shown))->toBe($shown);
})->with(array_map(fn (array $case): array => [$case[0]], [...readerHiddenTexts(), ...readerOrdinaryTexts()]));
