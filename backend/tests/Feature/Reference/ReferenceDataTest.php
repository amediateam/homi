<?php

use App\Services\Reference\ReferenceFile;

/*
 * WP-97, the committed reference data itself (`resources/reference/reference.json`, conventions in its README): every
 * first-level unit of Uzbekistan with its towns and districts, and the rules its consumers count on.
 */

/** @return array<string, array<string, mixed>> the cities by code */
function referenceCities(): array
{
    return array_column(app(ReferenceFile::class)->cities(), null, 'code');
}

/** @return array<string, array{city: string, code: string, names: array<string, string>}> every district by `city/code` */
function referenceDistricts(): array
{
    $districts = [];

    foreach (referenceCities() as $city) {
        foreach ($city['districts'] as $district) {
            $districts["{$city['code']}/{$district['code']}"] = ['city' => $city['code'], ...$district];
        }
    }

    return $districts;
}

it('holds every first-level unit with its towns and districts, the capital first', function (): void {
    // The codes are kept in searches, radars and links, so one never changes or moves to another region. Source: the 194
    // cities of regional rank and districts of the classifier, of which the city of Andijan is an entry of its own; Tashkent has Yangi Toshkent besides (README, "What changed").
    expect(array_map(fn (array $city): string => implode(' ', array_column($city['districts'], 'code')), referenceCities()))->toBe([
        'tashkent' => 'bektemir chilonzor mirobod mirzo_ulugbek olmazor sergeli shayxontohur uchtepa yakkasaroy yangi_toshkent yangihayot yashnobod yunusobod',
        'tashkent_region' => 'nurafshon angren bekobod chirchiq ohangaron olmaliq yangiyol bekobod_tumani boka bostonliq chinoz ohangaron_tumani oqqorgon ortachirchiq parkent piskent qibray quyichirchiq toshkent_tumani yangiyol_tumani yuqorichirchiq zangiota',
        'andijan' => '',
        'andijan_region' => 'xonobod andijon_tumani asaka baliqchi boston buloqboshi izboskan jalaquduq marhamat oltinkol paxtaobod qorgontepa shahrixon ulugnor xojaobod',
        'bukhara_region' => 'buxoro kogon buxoro_tumani gijduvon jondor kogon_tumani olot peshku qorakol qorovulbozor romitan shofirkon vobkent',
        'jizzakh_region' => 'jizzax arnasoy baxmal dostlik forish gallaorol mirzachol paxtakor sharof_rashidov yangiobod zafarobod zarbdor zomin',
        'kashkadarya_region' => 'qarshi shahrisabz chiroqchi dehqonobod guzor kasbi kitob kokdala koson mirishkor muborak nishon qamashi qarshi_tumani shahrisabz_tumani yakkabog',
        'navoi_region' => 'navoiy gozgon zarafshon karmana konimex navbahor nurota qiziltepa tomdi uchquduq xatirchi',
        'namangan_region' => 'namangan chortoq chust kosonsoy mingbuloq namangan_tumani norin pop toraqorgon uchqorgon uychi yangiqorgon',
        'samarkand_region' => 'samarqand kattaqorgon bulungur ishtixon jomboy kattaqorgon_tumani narpay nurobod oqdaryo pastdargom paxtachi payariq qoshrabot samarqand_tumani toyloq urgut',
        'surkhandarya_region' => 'termiz angor bandixon boysun denov jarqorgon muzrabot oltinsoy qiziriq qumqorgon sariosiyo sherobod shorchi termiz_tumani uzun',
        'syrdarya_region' => 'guliston shirin yangiyer boyovut guliston_tumani mirzaobod oqoltin sardoba sayxunobod sirdaryo xovos',
        'fergana_region' => 'fargona margilon qoqon quvasoy bagdod beshariq buvayda dangara fargona_tumani furqat oltiariq ozbekiston_tumani qoshtepa quva rishton sox toshloq uchkoprik yozyovon',
        'khorezm_region' => 'urganch xiva bogot gurlan hazorasp qoshkopir shovot tuproqqala urganch_tumani xiva_tumani xonqa yangiariq yangibozor',
        'karakalpakstan' => 'nukus amudaryo beruniy bozatov chimboy ellikqala kegeyli moynoq nukus_tumani qanlikol qongirot qoraozak shumanay taxiatosh taxtakopir tortkol xojayli',
    ])->and(array_keys(array_filter(referenceCities(), fn (array $city): bool => ! $city['is_region'])))->toBe(['tashkent', 'andijan']);
});

it('invents nothing for a new region: no metro, no zones, no price presets', function (): void {
    foreach (array_diff_key(referenceCities(), ['tashkent' => 1, 'tashkent_region' => 1, 'andijan' => 1]) as $city) {
        expect([$city['has_metro'], $city['zones'], $city['price_presets']])->toBe([false, [], []], $city['code']);
    }
});

it('gives a district code to one city only', function (): void {
    // The query parser finds the city of a named district by the district's code (`QueryParser::onlyCityOf()`).
    expect(array_keys(array_filter(array_count_values(array_column(referenceDistricts(), 'code')), fn (int $count): bool => $count > 1)))->toBe([]);
});

it('keeps every code within a launch link', function (): void {
    // `encodeLaunchFilter()` of @homi/search: a code has 2 to 31 characters, and a full link leaves 36 for both.
    expect(array_keys(referenceCities()))->each->toMatch('/^[a-z][a-z0-9_]{1,30}$/')
        ->and(array_column(referenceDistricts(), 'code'))->each->toMatch('/^[a-z][a-z0-9_]{1,30}$/')
        ->and(max(array_map(fn (array $district): int => strlen($district['city'].$district['code']), referenceDistricts())))->toBeLessThanOrEqual(36);
});

it('derives a district code from the Uzbek name', function (): void {
    foreach (referenceDistricts() as $key => $district) {
        expect($district['code'])->toBe(str_replace([' ', 'ʻ', 'ʼ'], ['_', '', ''], mb_strtolower($district['names']['uz'])), $key);
    }
});

it('says «tumani» in every language where a town has the plain name, and nowhere else', function (): void {
    $taken = array_count_values(array_map(fn (array $item): string => $item['names']['uz'], [...referenceCities(), ...referenceDistricts()]));

    foreach (referenceDistricts() as $key => $district) {
        ['ru' => $ru, 'uz' => $uz, 'en' => $en] = $district['names'];
        $full = str_ends_with($uz, ' tumani');

        expect($taken[$uz])->toBe(1, $key)
            ->and([str_ends_with($ru, ' район'), str_ends_with($en, ' district')])->toBe([$full, $full], $key);

        // The plain name of `ozbekiston_tumani` is the country's.
        if ($full && $district['code'] !== 'ozbekiston_tumani') {
            expect($taken)->toHaveKey(substr($uz, 0, -strlen(' tumani')), message: $key);
        }
    }
});

it('writes each language in its own letters, with one kind of apostrophe', function (): void {
    foreach ([...referenceCities(), ...referenceDistricts()] as $key => $item) {
        expect($item['names']['ru'])->toMatch('/^[А-Яа-яЁё -]+$/u', $key)
            ->and($item['names']['uz'])->toMatch('/^[A-Za-zʻʼ ]+$/u', $key)
            ->and($item['names']['en'])->toMatch('/^[A-Za-z ]+$/', $key);
    }
});

it('never shows one name twice in a list', function (string $locale): void {
    $names = fn (array $items): array => array_map(fn (array $item): string => $item['names'][$locale], $items);

    expect($names(referenceCities()))->toBe(array_unique($names(referenceCities())));

    foreach (referenceCities() as $city) {
        expect($names($city['districts']))->toBe(array_unique($names($city['districts'])), $city['code']);
    }
})->with(['ru', 'uz', 'en']);

it('gives every city a centre of its own', function (): void {
    // The Mini App keeps the map's last view under the centre with 4 decimals (`writeFit()`), Andijan and its region too.
    $centres = array_map(fn (array $city): string => sprintf('%.4f,%.4f', $city['lat'], $city['lon']), referenceCities());

    expect($centres)->toBe(array_unique($centres));

    foreach (referenceCities() as $city) {
        expect($city['lat'])->toBeBetween(37.1, 45.6, $city['code'])->and($city['lon'])->toBeBetween(55.9, 73.2, $city['code']);
    }
});
