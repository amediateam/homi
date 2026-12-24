<?php

use App\Enums\ListingOrigin;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Keyboards\ListingCardKeyboard;
use App\Telegram\Rendering\CardVariant;
use Tests\Support\Bot\CardFixtures;

/*
 * WP-53 step 5: the card's keyboard in every variant (BR-BOT-057, BR-BOT-004); the phone row is always the last one.
 */

/** @return list<list<array<string, mixed>>> */
function cardRows(?InlineKeyboard $keyboard): array
{
    return $keyboard?->toArray()['inline_keyboard'] ?? [];
}

/** @return list<list<string>> the labels by row */
function cardLabels(?InlineKeyboard $keyboard): array
{
    return array_map(static fn (array $row): array => array_map(static fn (array $button): string => $button['text'], $row), cardRows($keyboard));
}

it('has the four audited rows and the phone row in the default variant', function (): void {
    $keyboard = ListingCardKeyboard::card(CardFixtures::data(), CardVariant::Default, photos: true);
    $rows = cardRows($keyboard);

    expect(cardLabels($keyboard))->toBe([
        ['📱 Открыть в приложении', '📍 На карте'],
        ['🔗 Открыть оригинал', '📷 Ещё 4 фото'],
        ['⭐ В избранное', 'Это риелтор'],
        ['Уже сдано', 'Скрыть похожие'],
        ['📞 Показать номер'],
    ])
        ->and($rows[0][0])->toBe(['text' => '📱 Открыть в приложении', 'web_app' => ['url' => 'https://app.homi.test/?listing=100001'], 'style' => 'primary'])
        ->and($rows[0][1]['callback_data'])->toBe('k1:cd:'.CallbackCodec::toBase36(100001).':map')
        ->and($rows[1][0]['url'])->toBe('https://t.me/kanal_test/4001')
        ->and($rows[1][1]['callback_data'])->toBe('k1:cd:'.CallbackCodec::toBase36(100001).':ph')
        ->and($rows[2][0]['callback_data'])->toBe('k1:cd:'.CallbackCodec::toBase36(100001).':fv:1')
        ->and($rows[2][1]['callback_data'])->toBe('k1:cd:'.CallbackCodec::toBase36(100001).':ag:1')
        ->and($rows[3][0]['callback_data'])->toBe('k1:cd:'.CallbackCodec::toBase36(100001).':rt:1')
        ->and($rows[3][1]['callback_data'])->toBe('k1:cd:'.CallbackCodec::toBase36(100001).':hs')
        ->and($rows[4][0]['callback_data'])->toBe('k1:cd:'.CallbackCodec::toBase36(100001).':ct');
});

it('renders rows 3 and 4 while bot.card.actions is on (the default), and leaves them out while it is off', function (): void {
    $rows = static fn (CardVariant $variant): array => cardLabels(ListingCardKeyboard::card(CardFixtures::data(), $variant, photos: true));

    expect(config('bot.card.actions'))->toBeTrue()
        ->and($rows(CardVariant::Default)[2])->toBe(['⭐ В избранное', 'Это риелтор'])
        ->and($rows(CardVariant::Default))->toHaveCount(5);

    config(['bot.card.actions' => false]);

    expect($rows(CardVariant::Default))->toBe([
        ['📱 Открыть в приложении', '📍 На карте'],
        ['🔗 Открыть оригинал', '📷 Ещё 4 фото'],
        ['📞 Показать номер'],
    ])->and($rows(CardVariant::Rented))->toHaveCount(3);
});
it('with bot.dev010 on, shows Это риелтор only where agentShown, and ↩️ Не риелтор once voted', function (): void {
    config(['bot.dev010' => true]);
    $labels = static fn (array $with): array => cardLabels(ListingCardKeyboard::card(CardFixtures::data($with), CardVariant::Default, photos: true))[2];

    expect($labels([]))->toBe(['⭐ В избранное', 'Это риелтор'])
        ->and($labels(['isOwner' => false]))->toBe(['⭐ В избранное'])
        ->and($labels(['ownerVerified' => true]))->toBe(['⭐ В избранное'])
        ->and($labels(['agentVotedByViewer' => true]))->toBe(['⭐ В избранное', '↩️ Не риелтор']);
});

it('drops the buttons the listing has nothing for, and a row left empty', function (): void {
    $bare = CardFixtures::data(['lat' => null, 'lon' => null, 'sourceChannel' => null, 'sourcePostId' => null, 'hasPhone' => false, 'favorite' => true]);

    expect(cardLabels(ListingCardKeyboard::card($bare, CardVariant::Default, photos: false)))->toBe([
        ['📱 Открыть в приложении'],
        ['★ В избранном', 'Это риелтор'],
        ['Уже сдано', 'Скрыть похожие'],
    ])
        ->and(cardRows(ListingCardKeyboard::card($bare, CardVariant::Default, photos: false))[1][0]['callback_data'])->toEndWith(':fv:0');
});

it('swaps the lower rows in the rented variant', function (): void {
    $rows = cardRows(ListingCardKeyboard::card(CardFixtures::data(['rentedByViewer' => true]), CardVariant::Rented, photos: true));

    expect(array_map(static fn (array $row): array => array_column($row, 'text'), $rows))->toBe([
        ['📱 Открыть в приложении', '📍 На карте'],
        ['🔗 Открыть оригинал', '📷 Ещё 4 фото'],
        ['⭐ В избранное', '↩️ Не сдано'],
        ['📞 Показать номер'],
    ])->and($rows[2][1]['callback_data'])->toEndWith(':rt:0');
});

it('has no keyboard in the withdrawn variant', function (): void {
    expect(ListingCardKeyboard::card(CardFixtures::data(['withdrawn' => true]), CardVariant::Withdrawn, photos: true))->toBeNull();
});

it('lists the hide submenu with only the rows the listing has', function (): void {
    expect(cardLabels(ListingCardKeyboard::hideSubmenu(CardFixtures::data(), realtor: true)))->toBe([
        ['📢 Канал @kanal_test'], ['📍 Район Юнусабад'], ['👤 Этого риелтора'], ['✖️ Отмена'],
    ])
        ->and(cardLabels(ListingCardKeyboard::hideSubmenu(CardFixtures::data(['districtName' => null, 'districtCode' => null]), realtor: false)))
        ->toBe([['📢 Канал @kanal_test'], ['✖️ Отмена']]);
});

it('lists one radar per row, then the cancel button, with the pressed rule and the radar in the data', function (): void {
    $radar = '01JDQZ9M4V6S8K2N3P5R7T9W1X';
    $rows = cardRows(ListingCardKeyboard::radarChoice(CardFixtures::data(), 'hc', [$radar => '2-комн. · Юнусабад · до $700']));

    expect(array_map(static fn (array $row): array => array_column($row, 'text'), $rows))->toBe([['2-комн. · Юнусабад · до $700'], ['✖️ Отмена']])
        ->and($rows[0][0]['callback_data'])->toBe('k1:cd:'.CallbackCodec::toBase36(100001).':hc:'.$radar);
});

it('keeps every data string within 64 bytes for the largest number and radar key', function (): void {
    $card = CardFixtures::data(['number' => PHP_INT_MAX]);
    $radar = str_repeat('Z', 26);
    $keyboards = [
        ListingCardKeyboard::card($card, CardVariant::Default, photos: true),
        ListingCardKeyboard::card($card, CardVariant::Rented, photos: true),
        ListingCardKeyboard::hideSubmenu($card, realtor: true),
        ListingCardKeyboard::radarChoice($card, 'ha', [$radar => 'x']),
    ];

    foreach ($keyboards as $keyboard) {
        foreach (cardRows($keyboard) as $row) {
            foreach ($row as $button) {
                if (isset($button['callback_data'])) {
                    expect(strlen($button['callback_data']))->toBeLessThanOrEqual(64)
                        ->and(CallbackCodec::decode($button['callback_data']))->not->toBeNull();
                }
            }
        }
    }

    expect(ListingCardKeyboard::data(PHP_INT_MAX, 'ha', $radar))->toHaveLength(49);
});

it('labels the buttons in the viewer\'s language', function (): void {
    expect(cardLabels(ListingCardKeyboard::card(CardFixtures::data(['locale' => 'en']), CardVariant::Default, photos: true))[4])->toBe(['📞 Show number'])
        ->and(cardLabels(ListingCardKeyboard::card(CardFixtures::data(['locale' => 'uz']), CardVariant::Default, photos: true))[1][1])->toBe('📷 Yana 4 ta rasm');
});

it('keeps Это риелтор on an owner-verified native card while bot.dev010 is on', function (): void {
    config(['bot.dev010' => true]);
    $card = CardFixtures::data(['origin' => ListingOrigin::Native, 'ownerVerified' => true]);

    expect(cardLabels(ListingCardKeyboard::card($card, CardVariant::Default, photos: true))[2])
        ->toBe(['⭐ В избранное', 'Это риелтор'])
        ->and(ListingCardKeyboard::agentShown($card->with(['isOwner' => false])))->toBeFalse();
});

it('puts ⭐ beside the original on a rich card, which has its photos in it and no 📷 button (WP-66)', function (): void {
    $labels = static fn (array $with, CardVariant $variant): array => cardLabels(ListingCardKeyboard::rich(CardFixtures::data($with), $variant));

    expect($labels([], CardVariant::Default))->toBe([
        ['📱 Открыть в приложении', '📍 На карте'],
        ['🔗 Открыть оригинал', '⭐ В избранное'],
        ['Это риелтор'],
        ['Уже сдано', 'Скрыть похожие'],
        ['📞 Показать номер'],
    ])
        ->and($labels(['favorite' => true, 'rentedByViewer' => true], CardVariant::Rented))->toBe([
            ['📱 Открыть в приложении', '📍 На карте'],
            ['🔗 Открыть оригинал', '★ В избранном'],
            ['↩️ Не сдано'],
            ['📞 Показать номер'],
        ])
        ->and(ListingCardKeyboard::rich(CardFixtures::data(['withdrawn' => true]), CardVariant::Withdrawn))->toBeNull();

    config(['bot.card.actions' => false]);

    expect($labels([], CardVariant::Default))->toBe([
        ['📱 Открыть в приложении', '📍 На карте'],
        ['🔗 Открыть оригинал'],
        ['📞 Показать номер'],
    ]);
});
