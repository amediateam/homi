<?php

use App\Enums\Deal;
use App\Enums\SourceDriver;
use App\Enums\Telegram\DepositState;
use App\Services\Sources\Data\PriceInfo;
use App\Telegram\Rendering\ListingCardRenderer;
use App\Telegram\Rendering\RichCard;
use App\Telegram\Rendering\RichCardRenderer;
use Tests\Support\Bot\CardFixtures;
use Tests\Support\Bot\RichCards;
use Tests\Support\Telegram\FakeBotApi;

/*
 * WP-66: the body of the rich card. The fixture is the audit's card of `ListingCardRendererTest`, published yesterday at
 * 20:34 Tashkent.
 */

beforeEach(function (): void {
    $this->travelTo(now()->parse('2026-12-05 16:40:00', 'UTC'));
});

/**
 * @param  array<string, mixed>  $with
 * @param  list<string>  $media
 */
function richCardOf(array $with = [], array $media = [], ?string $heading = null): RichCard
{
    return app(RichCardRenderer::class)->render(CardFixtures::data($with), $media, $heading);
}

/**
 * The description of a card whose post is its only content.
 *
 * @return list<string>
 */
function richPostLines(string $post): array
{
    return RichCards::description(richCardOf(['originalText' => $post, 'summary' => null, 'renovation' => null, 'deposit' => DepositState::Unknown])->message);
}

it('renders the audit card in Russian, block by block', function (): void {
    $photo = static fn (string $media): array => ['type' => 'photo', 'photo' => ['type' => 'photo', 'media' => $media]];
    $bold = static fn (string $text): array => ['type' => 'bold', 'text' => $text];
    $cell = static fn (string|array $text): array => ['text' => $text, 'align' => 'left', 'valign' => 'middle'];
    $paragraph = static fn (string|array $text): array => ['type' => 'paragraph', 'text' => $text];

    expect(richCardOf([], ['file-a', 'file-b'])->message)->toBe([
        'blocks' => [
            ['type' => 'slideshow', 'blocks' => [$photo('file-a'), $photo('file-b')]],
            ['type' => 'heading', 'text' => '$500/мес', 'size' => 2],
            $paragraph([$bold('2-комн. квартира'), ' · аренда']),
            $paragraph('📊 на 20% ниже обычного у 12 ближайших в обычных домах (до ~0,3 км, ~$625/мес)'),
            ['type' => 'table', 'cells' => [
                [$cell($bold('Район')), $cell('Юнусабад · ЖК / ориентир')],
                [$cell($bold('Метро')), $cell('станция метро · ~7 км до центра')],
                [$cell($bold('Площадь')), $cell('30 м² · 7/9 этаж')],
                [$cell($bold('Сдаёт')), $cell('🏠 Хозяин')],
            ], 'is_bordered' => true],
            ['type' => 'details', 'summary' => '📝 Описание', 'blocks' => [
                $paragraph('🛠 евроремонт'),
                $paragraph('🔐 депозит'),
                $paragraph('📝 Из объявления: краткая выжимка'),
                $paragraph('Сдаётся квартира. Звоните: '.CardFixtures::MASKED),
            ]],
            $paragraph(['type' => 'italic', 'text' => '🔗 @kanal_test · 🕐 20:34, 1 дн. назад']),
        ],
        'skip_entity_detection' => true,
    ]);
});

it('writes its own words in Uzbek and English', function (string $locale, string $price, string $details, array $table): void {
    $rich = richCardOf(['locale' => $locale])->message;

    expect(RichCards::texts($rich))->toContain($price)->toContain($details)
        ->and(RichCards::table($rich))->toBe($table);
})->with([
    'uz' => ['uz', '$500/oy', '📝 Tavsif', [
        'Tuman' => 'Юнусабад · ЖК / ориентир', 'Metro' => 'станция метро · markazgacha ~7 km', 'Maydon' => '30 m² · 7/9 qavat', 'Beradi' => '🏠 Uy egasi',
    ]],
    'en' => ['en', '$500/month', '📝 Description', [
        'District' => 'Юнусабад · ЖК / ориентир', 'Metro' => 'станция метро · ~7 km to the centre', 'Area' => '30 m² · floor 7/9', 'Listed by' => '🏠 Owner',
    ]],
]);

it('leaves out every block that has no value: the title alone is a card', function (): void {
    $rich = richCardOf([
        'price' => null, 'market' => null, 'districtName' => null, 'place' => null, 'metroName' => null, 'area' => null, 'isOwner' => null,
        'renovation' => null, 'deposit' => DepositState::Unknown, 'summary' => null, 'originalText' => null, 'sourceChannel' => null,
    ], heading: ' ')->message;

    expect($rich['blocks'])->toBe([['type' => 'paragraph', 'text' => [['type' => 'bold', 'text' => '2-комн. квартира'], ' · аренда']]]);
});

it('writes a table row from the values it has', function (array $with, array $rows, array $absent): void {
    $table = RichCards::table(richCardOf($with)->message);

    expect($table)->toMatchArray($rows)
        ->and(array_intersect(array_keys($table), $absent))->toBe([]);
})->with([
    'no metro: the distance stands with the district' => [['metroName' => null], ['Район' => 'Юнусабад · ЖК / ориентир · ~7 км до центра'], ['Метро']],
    'a metro without the distance' => [['centerKm' => null], ['Метро' => 'станция метро', 'Район' => 'Юнусабад · ЖК / ориентир'], []],
    'a landmark without a district' => [['districtName' => null], ['Район' => 'ЖК / ориентир'], []],
    'an area without the number of floors' => [['floorsTotal' => null], ['Площадь' => '30 м²'], []],
    'an area of zero' => [['area' => 0.0], [], ['Площадь']],
]);

it('writes the price of each deal as the heading', function (Deal $deal, PriceInfo $price, ?string $heading): void {
    $blocks = richCardOf(['deal' => $deal, 'price' => $price])->message['blocks'];

    expect(array_column(array_filter($blocks, static fn (array $block): bool => $block['type'] === 'heading'), 'text'))->toBe($heading === null ? [] : [$heading]);
})->with([
    'a sale' => [Deal::Sale, new PriceInfo('$85 000', null, null, [], 85000, null), '$85 000'],
    'by the day' => [Deal::RentDaily, new PriceInfo('$45', '/сутки', null, [], 45, null), '$45/сутки'],
    'a blank price' => [Deal::RentLong, new PriceInfo(' ', '/мес', null, [], null, null), null],
]);

it('names the owner only where the source or HOMI says so', function (?bool $isOwner, bool $verified, bool $self, bool $named): void {
    $with = ['isOwner' => $isOwner, 'ownerVerified' => $verified, 'ownerSelf' => $self];

    expect(RichCards::table(richCardOf($with)->message)['Сдаёт'] ?? null)->toBe($named ? '🏠 Хозяин' : null)
        ->and(RichCards::table(richCardOf([...$with, 'deal' => Deal::Sale])->message)['Продаёт'] ?? null)->toBe($named ? '🏠 Хозяин' : null);
})->with([
    'the source says owner' => [true, false, false, true],
    'unknown' => [null, false, false, false],
    'unknown, the number confirmed' => [null, true, false, true],
    'unknown, placed by himself' => [null, false, true, true],
    'a realtor' => [false, false, false, false],
    'a realtor with a confirmed number' => [false, true, false, false],
    'a realtor who placed it himself' => [false, false, true, false],
]);

it('keeps the classic card as it was for a listing the owner placed himself', function (): void {
    $html = static fn (bool $self): string => app(ListingCardRenderer::class)->render(CardFixtures::data(['ownerSelf' => $self]))->html;

    expect($html(true))->toBe($html(false));
});

it('shows the author\'s text as it was written in every block: nothing is HTML and nothing is escaped (DEC-52)', function (): void {
    $rich = richCardOf([
        'title' => '<b>x</b> & "y" &amp;',
        'districtName' => 'A & <B>',
        'place' => '<i>z</i> &lt;',
        'metroName' => 'M & <N>',
        'market' => CardFixtures::market(['scope' => 'district', 'district' => 'D & <E> &amp;']),
        'renovation' => '<u>евро</u> & "люкс"',
        'summary' => 'a < b & c &quot;',
        'originalText' => '</blockquote><a href="https://evil.test">t</a> &amp; '.CardFixtures::MASKED,
    ], heading: '📡 Радар: <r> & s')->message;

    expect(RichCards::texts($rich))
        ->toContain('📡 Радар: <r> & s')
        ->toContain('<b>x</b> & "y" &amp; · аренда')
        ->toContain('A & <B> · <i>z</i> &lt;')
        ->toContain('M & <N> · ~7 км до центра')
        ->toContain('📊 на 20% ниже обычного (D & <E> &amp;, ~$625/мес)')
        ->toContain('🛠 <u>евро</u> & "люкс"')
        ->toContain('📝 Из объявления: a < b & c &quot;')
        ->toContain('</blockquote><a href="https://evil.test">t</a> &amp; '.CardFixtures::MASKED);
});

it('keeps a post of 4 000 characters whole and cuts a longer one to them', function (string $post, string $shown): void {
    expect(richPostLines($post))->toBe([$shown]);
})->with([
    '4 000' => [str_repeat('я', 4000), str_repeat('я', 4000)],
    '4 001' => [str_repeat('я', 4001), str_repeat('я', 3999).'…'],
]);

it('writes a post of 60 lines line by line and joins the rest of a longer one', function (int $lines, string $last): void {
    $shown = richPostLines(implode("\n", array_map(static fn (int $line): string => "строка {$line}", range(1, $lines))));

    expect($shown)->toHaveCount(60)
        ->and($shown[58])->toBe('строка 59')
        ->and($shown[59])->toBe($last);
})->with([
    '60' => [60, 'строка 60'],
    '62' => [62, 'строка 60 строка 61 строка 62'],
]);

it('drops the lines of a post nobody can see and keeps a line of one emoji', function (): void {
    expect(richPostLines("первая\n\n \u{00A0}\r\n\u{200B}\n\u{2800}\n\u{FE0F}\n🏠\nпоследняя"))->toBe(['первая', '🏠', 'последняя'])
        ->and(richPostLines("\u{200B}\n\u{2800}"))->toBe([]);
});

it('stays within the limits of the Bot API with ten photos and the longest post', function (): void {
    $card = richCardOf(
        ['originalText' => str_repeat("🔑\n", 2000), 'summary' => str_repeat('ж', 1000), 'metaSource' => SourceDriver::Stub, 'rentedByViewer' => true],
        array_map(static fn (int $i): string => "file-{$i}", range(1, 10)),
        '📡 Радар: Юнусабад',
    );

    expect(FakeBotApi::violationsOf('sendRichMessage', ['chat_id' => 1, 'rich_message' => $card->message, 'reply_markup' => $card->keyboard?->toArray()]))->toBe([])
        ->and(substr_count(implode('', RichCards::description($card->message)), '🔑'))->toBe(2000);

    // The 500 blocks a rich message may have; every object with a `type` is counted, so more than Telegram counts.
    $objects = 0;
    $message = $card->message;
    array_walk_recursive($message, static function (mixed $value, int|string $key) use (&$objects): void {
        $objects += $key === 'type' ? 1 : 0;
    });
    expect($objects)->toBeLessThanOrEqual(500);
});

it('puts the demo marker, the radar\'s heading and the rented line between the photos and the price', function (): void {
    $rich = richCardOf(['metaSource' => SourceDriver::Stub, 'rentedByViewer' => true], ['file-a'], '📡 Радар: Юнусабад')->message;

    expect(array_column($rich['blocks'], 'type'))->toBe(['photo', 'paragraph', 'paragraph', 'paragraph', 'heading', 'paragraph', 'paragraph', 'table', 'details', 'paragraph'])
        ->and(array_slice(RichCards::texts($rich), 0, 4))->toBe([
            '🧪 Демо-данные', '📡 Радар: Юнусабад', '🚫 Сдано — по вашей отметке (для других снимем, когда подтвердят)', '$500/мес',
        ]);
});

it('renders a withdrawn listing as its title and the notice, without photos and a keyboard', function (): void {
    $card = richCardOf(['withdrawn' => true, 'rentedByViewer' => true, 'metaSource' => SourceDriver::Stub], ['file-a'], '📡 Радар: Юнусабад');

    expect(RichCards::texts($card->message))->toBe(['🧪 Демо-данные', '2-комн. квартира · аренда', '🚫 Объявление снято'])
        ->and(RichCards::media($card->message))->toBe([])
        ->and($card->keyboard)->toBeNull();
});
