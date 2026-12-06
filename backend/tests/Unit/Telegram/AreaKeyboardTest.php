<?php

use App\Models\User;
use App\Services\Sources\SourceContext;
use App\Services\Telegram\WizardReference;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Keyboards\AreaKeyboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Bot\WizardReferenceFixture;
use Tests\TestCase;

/*
 * WP-54 step 5, unit test 2: the keyboard of the area step over the six-city fixture. Rows, the alphabetical order per
 * locale, the length of every `callback_data` for the largest city, and the whole-city label of DEC-54 in ru, uz, en.
 */

uses(TestCase::class, RefreshDatabase::class);

/** The keyboard of a city, every district code ticked that `$ticked` names, as rows of [label, data]. */
function areaRows(string $code, string $locale = 'ru', array $ticked = [], array $zones = [], bool $metro = false): array
{
    WizardReferenceFixture::bind();
    $reference = WizardReference::for(new SourceContext($locale, 'USD', User::factory()->create()));
    $city = $reference->city($code);
    $sorted = AreaKeyboard::sorted($reference->districts($code), $locale);
    $sid = 'abc123';
    $keyboard = AreaKeyboard::for($reference->cities(), $city, $sorted, $ticked, $zones, $metro, $locale, static fn (string $op, ?string $value): string => CallbackCodec::encode('wz', ...($value === null ? [$sid, $op] : [$sid, $op, $value])));

    return array_map(static fn (array $row): array => array_map(static fn (array $button): array => [$button['text'], $button['callback_data']], $row), $keyboard->toArray()['inline_keyboard']);
}

it('puts the six cities three per row in the reference order, the current one ticked', function (): void {
    $rows = areaRows('fergana');

    expect(array_map(static fn (array $row): array => array_column($row, 0), array_slice($rows, 0, 2)))->toBe([
        ['Ташкент', 'Ташкентская область', 'Андижан'],
        ['Наманган', 'Коканд', '✅ Фергана'],
    ])->and($rows[0][0][1])->toBe('k1:wz:abc123:ct:0')
        ->and($rows[1][2][1])->toBe('k1:wz:abc123:ct:5');
});

it('shows the zone and metro rows for Tashkent only', function (string $code, bool $zones): void {
    $labels = array_merge(...array_map(static fn (array $row): array => array_column($row, 0), areaRows($code)));

    expect(in_array('🏛 Центр', $labels, true))->toBe($zones)
        ->and(in_array('🏙 Ближе к центру', $labels, true))->toBe($zones)
        ->and(in_array('🚇 Рядом с метро (до ~1 км)', $labels, true))->toBe($zones);
})->with([['tashkent', true], ['tashkent_region', false], ['andijan', false], ['kokand', false], ['fergana', false]]);

it('lays the districts two per row in alphabetical order of the locale', function (string $locale): void {
    WizardReferenceFixture::bind();
    $reference = WizardReference::for(new SourceContext($locale, 'USD', User::factory()->create()));
    $names = array_map(static fn ($district): string => $district->name, $reference->districts('tashkent'));
    $collator = new Collator(['ru' => 'ru_RU', 'uz' => 'uz_Latn_UZ', 'en' => 'en_US'][$locale]);
    $collator->sort($names);
    $rows = array_slice(areaRows('tashkent', $locale), 2, -1);
    $districts = array_slice($rows, 2);

    expect(array_merge(...array_map(static fn (array $row): array => array_column($row, 0), $districts)))->toBe($names)
        ->and(array_map('count', $districts))->each->toBeLessThanOrEqual(2)
        ->and(count($districts))->toBe(6);
})->with(['ru', 'uz', 'en']);

it('ends with the whole city, ticked while nothing is chosen, and «Готово (N)»', function (): void {
    expect(array_column(areaRows('fergana')[array_key_last(areaRows('fergana'))], 0))->toBe(['✅ Фергана целиком', 'Готово (0)']);

    $ticked = areaRows('fergana', 'ru', ['fergana_03', 'fergana_07']);
    expect(array_column($ticked[array_key_last($ticked)], 0))->toBe(['Фергана целиком', 'Готово (2)'])
        ->and(array_values(array_filter(array_merge(...$ticked), static fn (array $button): bool => str_starts_with($button[0], '✅'))))->toHaveCount(3);

    $zoned = areaRows('tashkent', 'ru', [], ['center']);
    expect(array_column($zoned[array_key_last($zoned)], 0))->toBe(['Ташкент целиком', 'Готово (0)']);
});

it('labels the whole city «<Город> целиком» in ru, «Butun <city>» in uz, «All of <city>» in en, always with the data wc', function (string $locale, array $labels): void {
    foreach (array_keys(WizardReferenceFixture::COUNTS) as $i => $code) {
        $rows = areaRows($code, $locale, ['x']);
        $last = $rows[array_key_last($rows)];

        expect($last[0])->toBe([$labels[$i], 'k1:wz:abc123:wc']);
    }
})->with([
    'ru' => ['ru', ['Ташкент целиком', 'Ташкентская область целиком', 'Андижан целиком', 'Наманган целиком', 'Коканд целиком', 'Фергана целиком']],
    'uz' => ['uz', ['Butun Toshkent', 'Butun Toshkent viloyati', 'Butun Andijon', 'Butun Namangan', 'Butun Qoʻqon', 'Butun Fargʻona']],
    'en' => ['en', ['All of Tashkent', 'All of Tashkent Region', 'All of Andijan', 'All of Namangan', 'All of Kokand', 'All of Fergana']],
]);

it('keeps every callback_data within 64 bytes for the largest city', function (): void {
    $largest = array_search(max(WizardReferenceFixture::COUNTS), WizardReferenceFixture::COUNTS, true);
    $data = array_column(array_merge(...areaRows((string) $largest)), 1);

    expect($data)->toHaveCount(6 + 22 + 2)
        ->and(array_map('strlen', $data))->each->toBeLessThanOrEqual(64)
        ->and($data)->each->toMatch('/^k1:wz:abc123:(ct|ds):[0-9a-z]{1,2}$|^k1:wz:abc123:(wc|dn)$/');
});

it('gives Kokand only the cities, the whole city and «Готово (0)»', function (): void {
    $rows = areaRows('kokand');

    expect($rows)->toHaveCount(3)
        ->and(array_column($rows[2], 0))->toBe(['✅ Коканд целиком', 'Готово (0)']);
});
