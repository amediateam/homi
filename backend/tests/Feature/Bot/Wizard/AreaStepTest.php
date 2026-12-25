<?php

use App\Telegram\Rendering\BotText;
use Tests\Support\Bot\Conversation;
use Tests\Support\Bot\WizardHarness;

/*
 * WP-54 step 5, feature test 3: the area step (BOT-040) in its legacy behaviour (`bot.dev026` off) over the six-city
 * fixture. The DEV-026 cases are `todo`.
 */

beforeEach(function (): void {
    $this->reference = WizardHarness::install();
});

/** Steps 1–3 for a flat to let long, any number of rooms: the area step of Tashkent, step 4 of 8. */
function areaStep(string $locale = 'ru', string $user = 'A'): Conversation
{
    return WizardHarness::drive(conversation($user, $locale), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно');
}

/** The text of step 5 (budget, rent_long) for a city with a typical price, as parts of an expectation. */
function budgetParts(string $city, string $price, bool $belowMarket, string $context = '🏠 Аренда · квартира'): array
{
    return ['parts' => array_values(array_filter([
        ['bot.wizard.frame.step', ['n' => '5', 'm' => '8']],
        $context,
        'bot.wizard.budget.question.rent_long',
        ['bot.wizard.budget.median_month', ['city' => $city, 'price' => $price]],
        $belowMarket ? 'bot.wizard.budget.below_market_hint' : null,
    ]))];
}

it('shows Tashkent: the cities with ✅ Ташкент, three zone buttons, the districts, ✅ Ташкент целиком, Готово (0)', function (): void {
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat');
    $chat->press('✅ Не важно')->expectSilent()->expectEdit(['parts' => [
        ['bot.wizard.frame.step', ['n' => '4', 'm' => '8']], '🏠 Аренда · квартира', 'TXT-BOT-015', 'TXT-BOT-016',
    ]], [
        ['✅ Ташкент', 'Ташкентская область', 'Андижан'],
        ['Наманган', 'Коканд', 'Фергана'],
        ['🏛 Центр', '🏙 Ближе к центру'],
        ['🚇 Рядом с метро (до ~1 км)'],
        ['Алмазар', 'Бектемир'],
        ['Мирабад', 'Мирзо-Улугбек'],
        ['Сергели', 'Учтепа'],
        ['Чиланзар', 'Шайхантахур'],
        ['Юнусабад', 'Яккасарай'],
        ['Янгихаёт', 'Яшнабад'],
        ['✅ Ташкент целиком', 'Готово (0)'],
        ['bot.buttons.back', 'bot.wizard.cancel'],
    ]);
});

it('ticks two districts in place, unticks the whole city, counts them, and Готово goes to step 5 with them', function (): void {
    $chat = areaStep();
    $chat->press('Чиланзар')->expectSilent()->expectEdit(['parts' => [
        ['bot.wizard.frame.step', ['n' => '4', 'm' => '8']], '🏠 Аренда · квартира', 'TXT-BOT-015', 'TXT-BOT-016',
    ]]);
    $chat->press('Юнусабад')->expectSilent();
    $chat->expectEdit(['parts' => [['bot.wizard.frame.step', ['n' => '4', 'm' => '8']], '🏠 Аренда · квартира', 'TXT-BOT-015', 'TXT-BOT-016']]);
    $keyboard = WizardHarness::lastKeyboard($chat);

    expect($keyboard[7])->toBe(['✅ Чиланзар', 'Шайхантахур'])
        ->and($keyboard[8])->toBe(['✅ Юнусабад', 'Яккасарай'])
        ->and($keyboard[10])->toBe(['Ташкент целиком', 'Готово (2)']);

    $chat->press('✅ Юнусабад')->expectSilent()->expectEdit(['parts' => [['bot.wizard.frame.step', ['n' => '4', 'm' => '8']], '🏠 Аренда · квартира', 'TXT-BOT-015', 'TXT-BOT-016']]);
    $chat->press('Юнусабад')->expectSilent()->expectEdit(['parts' => [['bot.wizard.frame.step', ['n' => '4', 'm' => '8']], '🏠 Аренда · квартира', 'TXT-BOT-015', 'TXT-BOT-016']]);
    $chat->press('Готово (2)')->expectSilent()->expectEdit(budgetParts('Ташкент', '$700', true));

    expect(WizardHarness::filters())->toMatchArray(['city' => 'tashkent', 'districts' => ['chilonzor', 'yunusobod'], 'zones' => []]);
});

it('restores the whole city when the last tick goes, and the whole city clears districts and zones in place', function (): void {
    $chat = areaStep();
    $chat->press('Чиланзар');
    WizardHarness::skip($chat);
    $chat->press('✅ Чиланзар');
    WizardHarness::skip($chat);

    expect(WizardHarness::lastKeyboard($chat)[10])->toBe(['✅ Ташкент целиком', 'Готово (0)']);

    $chat->press('Сергели');
    WizardHarness::skip($chat);
    $chat->press('Ташкент целиком');
    WizardHarness::skip($chat);

    expect(WizardHarness::state()?->step)->toBe('area')
        ->and(WizardHarness::filters())->toMatchArray(['districts' => [], 'zones' => []])
        ->and(WizardHarness::lastKeyboard($chat)[10])->toBe(['✅ Ташкент целиком', 'Готово (0)']);
});

it('treats Готово (0) as the whole city', function (): void {
    $chat = areaStep();
    $chat->press('Готово (0)')->expectSilent()->expectEdit(budgetParts('Ташкент', '$700', true));

    expect(WizardHarness::filters())->toMatchArray(['city' => 'tashkent', 'districts' => [], 'zones' => []]);
});

it('jumps to step 5 with another city and its whole city (legacy LB-BOT-002)', function (): void {
    $chat = areaStep();
    $chat->press('Чиланзар');
    WizardHarness::skip($chat);
    $chat->press('Андижан')->expectSilent()->expectEdit(budgetParts('Андижан', '$300', false));

    expect(WizardHarness::filters())->toMatchArray(['city' => 'andijan', 'districts' => [], 'zones' => [], 'near_metro' => false]);
});

it('jumps to step 5 on «Центр» with the ticked districts cleared silently (LB-BOT-001, LB-BOT-031)', function (): void {
    $chat = areaStep();
    $chat->press('Чиланзар');
    WizardHarness::skip($chat);
    $chat->press('🏛 Центр')->expectSilent()->expectEdit(budgetParts('Ташкент', '$700', true));

    expect(WizardHarness::filters())->toMatchArray(['zones' => ['center'], 'districts' => []]);

    $chat->press('bot.buttons.back');
    WizardHarness::skip($chat);
    expect(WizardHarness::lastKeyboard($chat)[2])->toBe(['✅ 🏛 Центр', '🏙 Ближе к центру'])
        ->and(WizardHarness::lastKeyboard($chat)[10])->toBe(['Ташкент целиком', 'Готово (0)']);
});

it('jumps to step 5 on «Рядом с метро» with the districts kept (LB-BOT-001)', function (): void {
    $chat = areaStep();
    $chat->press('Чиланзар');
    WizardHarness::skip($chat);
    $chat->press('🚇 Рядом с метро (до ~1 км)')->expectSilent()->expectEdit(budgetParts('Ташкент', '$700', true));

    expect(WizardHarness::filters())->toMatchArray(['near_metro' => true, 'districts' => ['chilonzor']]);
});

it('drops near_metro when another city without a metro is chosen', function (): void {
    $chat = areaStep();
    $chat->press('🚇 Рядом с метро (до ~1 км)');
    WizardHarness::skip($chat);
    $chat->press('bot.buttons.back');
    WizardHarness::skip($chat);
    $chat->press('Фергана');

    expect(WizardHarness::filters())->toMatchArray(['city' => 'fergana', 'near_metro' => false]);
});

it('shows Kokand with the whole city and Готово (0) only, and the Kokand hint', function (): void {
    $chat = areaStep();
    $chat->press('Коканд');
    WizardHarness::skip($chat);
    $chat->press('bot.buttons.back')->expectSilent()->expectEdit(['parts' => [
        ['bot.wizard.frame.step', ['n' => '4', 'm' => '8']], '🏠 Аренда · квартира', 'TXT-BOT-015', ['bot.wizard.area.hint_kokand', ['city' => 'Коканд']],
    ]], [
        ['Ташкент', 'Ташкентская область', 'Андижан'],
        ['Наманган', '✅ Коканд', 'Фергана'],
        ['✅ Коканд целиком', 'Готово (0)'],
        ['bot.buttons.back', 'bot.wizard.cancel'],
    ]);
});

it('labels Fergana «Фергана целиком» with the city hint, and the region with its own hint', function (): void {
    $chat = areaStep();
    $chat->press('Фергана');
    WizardHarness::skip($chat);
    $chat->press('bot.buttons.back')->expectSilent()->expectEdit(['parts' => [
        ['bot.wizard.frame.step', ['n' => '4', 'm' => '8']], '🏠 Аренда · квартира', 'TXT-BOT-015', ['bot.wizard.area.hint_city', ['city' => 'Фергана']],
    ]]);

    expect(WizardHarness::lastKeyboard($chat)[11])->toBe(['✅ Фергана целиком', 'Готово (0)'])
        ->and(WizardHarness::lastKeyboard($chat))->toHaveCount(2 + 9 + 2);

    $chat->press('Ташкентская область');
    WizardHarness::skip($chat);
    $chat->press('bot.buttons.back')->expectSilent()->expectEdit(['parts' => [
        ['bot.wizard.frame.step', ['n' => '4', 'm' => '8']], '🏠 Аренда · квартира', 'TXT-BOT-015', ['bot.wizard.area.hint_region', ['city' => 'Ташкентская область']],
    ]]);

    expect(WizardHarness::lastKeyboard($chat)[13])->toBe(['✅ Ташкентская область целиком', 'Готово (0)']);
});

it('goes Back to the rooms step with its tick, or to the object step when the rooms step is skipped', function (): void {
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '2');
    $chat->press('bot.buttons.back')->expectSilent()->expectEdit(
        ['parts' => [['bot.wizard.frame.step', ['n' => '3', 'm' => '8']], '🏠 Аренда · квартира · 2 комн.', 'TXT-BOT-014']],
        [['1', '✅ 2', '3', '4+'], ['1–2', '2–3', 'Не важно'], ['bot.buttons.back', 'bot.wizard.cancel']],
    );

    $other = WizardHarness::drive($chat->as('B'), 'bot.wizard.deal.rent_long', 'bot.wizard.object.commercial');
    $other->press('bot.buttons.back')->expectSilent()->expectEdit(['parts' => [['bot.wizard.frame.step', ['n' => '2', 'm' => '7']], '🏠 Аренда · помещение', 'TXT-BOT-013']]);
});

it('shows the city chosen last when Back leaves step 5', function (): void {
    $chat = areaStep();
    $chat->press('Наманган');
    WizardHarness::skip($chat);
    $chat->press('bot.buttons.back');
    WizardHarness::skip($chat);

    expect(WizardHarness::lastKeyboard($chat)[1])->toBe(['✅ Наманган', 'Коканд', 'Фергана'])
        ->and(WizardHarness::state()?->step)->toBe('area');
});

it('labels the step in English, the cities by their exonyms', function (): void {
    $chat = WizardHarness::drive(conversation('A', 'en'), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ '.BotText::plain('wizard.rooms.any', [], 'en'));
    $keyboard = WizardHarness::lastKeyboard($chat);

    expect($keyboard[0])->toBe(['✅ Tashkent', 'Tashkent Region', 'Andijan'])
        ->and($keyboard[1])->toBe(['Namangan', 'Kokand', 'Fergana'])
        ->and($keyboard[10])->toBe(['✅ All of Tashkent', 'Done (0)'])
        ->and($keyboard[11])->toBe([BotText::plain('buttons.back', [], 'en'), BotText::plain('wizard.cancel', [], 'en')]);
});

it('answers bot.common.source_unavailable while the reference is down, and keeps the state', function (): void {
    $chat = areaStep();
    $before = WizardHarness::state();
    $this->reference->down = true;
    $chat->press('Чиланзар')->expectToast('bot.common.source_unavailable');

    expect(WizardHarness::state()?->toData())->toBe($before?->toData());

    $this->reference->down = false;
    $chat->press('Чиланзар')->expectSilent()->expectEdit(['parts' => [['bot.wizard.frame.step', ['n' => '4', 'm' => '8']], '🏠 Аренда · квартира', 'TXT-BOT-015', 'TXT-BOT-016']]);
});

it('treats a district that left the reference, or a position it never rendered, as an outdated button', function (string $data): void {
    $chat = areaStep();
    $sid = WizardHarness::store()->current()?->sid;
    $this->reference->drop = ['olmazor'];
    $before = WizardHarness::filters();
    $chat->pressData(str_replace('<sid>', (string) $sid, $data))->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();

    expect(WizardHarness::filters())->toBe($before);
})->with(['k1:wz:<sid>:ds:0', 'k1:wz:<sid>:ds:zz', 'k1:wz:<sid>:ct:9', 'k1:wz:<sid>:zn:far', 'k1:wz:<sid>:dn:1', 'k1:wz:<sid>:wc:1', 'k1:wz:<sid>:ds']);

it('treats a press on the area keyboard as outdated once the rendered district list changed', function (): void {
    $chat = areaStep();
    $sid = WizardHarness::store()->current()?->sid;
    $this->reference->extra = ['tashkent' => [['code' => 'abay', 'name' => 'Абай']]];
    $chat->pressData("k1:wz:{$sid}:ds:1")->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();

    expect(WizardHarness::filters()['districts'])->toBe([]);
});

it('takes a press on the current city as a silent no-op that keeps the districts and the step', function (): void {
    $chat = areaStep();
    WizardHarness::then($chat, 'Чиланзар');
    $before = WizardHarness::filters();
    $chat->press('✅ Ташкент')->expectSilent();
    WizardHarness::skip($chat);

    expect(WizardHarness::filters())->toBe($before)
        ->and(WizardHarness::state()?->step)->toBe('area')
        ->and(WizardHarness::lastKeyboard($chat)[10])->toBe(['Ташкент целиком', 'Готово (1)']);
});

it('re-renders step 4 on a city, zone or metro press and advances only on Готово (DEV-026)', function (): void {})->todo();
it('adds the line wizard.area.zone_cleared_districts when a zone clears districts (DEV-026)', function (): void {})->todo();
it('clears the zone when a district is ticked while a zone is on (DEV-026)', function (): void {})->todo();
