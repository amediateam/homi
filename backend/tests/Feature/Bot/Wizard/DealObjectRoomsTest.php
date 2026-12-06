<?php

use App\Telegram\Conversations\RadarWizard\StepGraph;
use Tests\Support\Bot\WizardHarness;

/*
 * WP-54 step 4, feature test 2: steps 1–3 (BOT-037, BOT-038, BOT-039). The object options per deal, the rooms step and
 * its default, the context line, the skip of the rooms step, a deal change, a forged object; DEV-046 (`todo`).
 */

beforeEach(function (): void {
    WizardHarness::install();
});

it('offers the objects of each deal in the legacy layout, none ticked', function (string $deal, string $context, array $rows): void {
    $chat = WizardHarness::drive(conversation());
    $chat->press('bot.wizard.deal.'.$deal)->expectSilent()->expectEdit(
        ['parts' => [['bot.wizard.frame.step', ['n' => '2', 'm' => $deal === 'sale' ? '6' : ($deal === 'rent_daily' ? '7' : '8')]], $context, 'TXT-BOT-013']],
        [...$rows, ['bot.buttons.back', 'bot.wizard.cancel']],
    );
})->with([
    'rent_long' => ['rent_long', '🏠 Аренда · любой объект', [
        ['bot.wizard.object.flat', 'bot.wizard.object.house'],
        ['bot.wizard.object.flat_or_house', 'bot.wizard.object.room'],
        ['bot.wizard.object.commercial'],
    ]],
    'rent_daily' => ['rent_daily', '🏠 Посуточно · любой объект', [
        ['bot.wizard.object.flat', 'bot.wizard.object.house'],
        ['bot.wizard.object.room'],
    ]],
    'sale' => ['sale', '🏠 Покупка · любой объект', [
        ['bot.wizard.object.flat', 'bot.wizard.object.house'],
        ['bot.wizard.object.flat_or_house', 'bot.wizard.object.land'],
        ['bot.wizard.object.commercial'],
    ]],
]);

it('asks the rooms with «✅ Не важно» by default and writes «2–3 комн.» into the context', function (): void {
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long');
    $chat->press('bot.wizard.object.flat')->expectSilent()->expectEdit(
        ['parts' => [['bot.wizard.frame.step', ['n' => '3', 'm' => '8']], '🏠 Аренда · квартира', 'TXT-BOT-014']],
        [['1', '2', '3', '4+'], ['1–2', '2–3', '✅ Не важно'], ['bot.buttons.back', 'bot.wizard.cancel']],
    );
    $chat->press('2–3')->expectSilent()->expectEdit(['parts' => [
        ['bot.wizard.frame.step', ['n' => '4', 'm' => '8']], '🏠 Аренда · квартира · 2–3 комн.', 'TXT-BOT-015', 'bot.wizard.area.hint_tashkent',
    ]]);

    expect(WizardHarness::filters())->toMatchArray(['deal' => 'rent_long', 'types' => ['apartment'], 'rooms_min' => 2, 'rooms_max' => 3]);

    $chat->press('bot.buttons.back')->expectSilent()->expectEdit(
        ['parts' => [['bot.wizard.frame.step', ['n' => '3', 'm' => '8']], '🏠 Аренда · квартира · 2–3 комн.', 'TXT-BOT-014']],
        [['1', '2', '3', '4+'], ['1–2', '✅ 2–3', 'Не важно'], ['bot.buttons.back', 'bot.wizard.cancel']],
    );
    $chat->press('4+')->expectSilent()->expectEdit(['parts' => [
        ['bot.wizard.frame.step', ['n' => '4', 'm' => '8']], '🏠 Аренда · квартира · 4+ комн.', 'TXT-BOT-015', 'bot.wizard.area.hint_tashkent',
    ]]);

    expect(WizardHarness::filters())->toMatchArray(['rooms_min' => 4, 'rooms_max' => null]);
});

it('keeps the rooms step for a house and «Квартира или дом», and skips it for the other objects', function (string $deal, string $object, bool $rooms): void {
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.'.$deal);
    $chat->press('bot.wizard.object.'.$object);

    expect(WizardHarness::state()?->step)->toBe($rooms ? 'rooms' : 'area');
})->with([
    ['rent_long', 'house', true],
    ['rent_long', 'flat_or_house', true],
    ['rent_long', 'room', false],
    ['rent_long', 'commercial', false],
    ['rent_daily', 'room', false],
    ['sale', 'land', false],
    ['sale', 'commercial', false],
]);

it('goes from sale and «Участок» straight to the area as step 3 of 5', function (): void {
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.sale');
    $chat->press('bot.wizard.object.land')->expectSilent()->expectEdit(['parts' => [
        ['bot.wizard.frame.step', ['n' => '3', 'm' => '5']], '🏠 Покупка · участок', 'TXT-BOT-015', 'bot.wizard.area.hint_tashkent',
    ]]);

    expect(WizardHarness::filters())->toMatchArray(['deal' => 'sale', 'types' => ['land'], 'rooms_min' => null, 'rooms_max' => null]);
});

it('clears object and rooms when Back reaches step 1 and another deal is chosen', function (): void {
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '2');
    $chat->press('bot.buttons.back');
    WizardHarness::skip($chat);
    $chat->press('bot.buttons.back');
    WizardHarness::skip($chat);
    $chat->press('bot.buttons.back')->expectSilent()->expectEdit(
        ['parts' => [['bot.wizard.frame.step', ['n' => '1', 'm' => '8']], '🏠 Аренда · квартира · 2 комн.', 'TXT-BOT-012']],
        [['✅ 🔑 Снять надолго'], ['bot.wizard.deal.rent_daily'], ['bot.wizard.deal.sale'], ['bot.wizard.cancel']],
    );
    $chat->press('bot.wizard.deal.sale')->expectSilent()->expectEdit(
        ['parts' => [['bot.wizard.frame.step', ['n' => '2', 'm' => '6']], '🏠 Покупка · любой объект', 'TXT-BOT-013']],
        [['bot.wizard.object.flat', 'bot.wizard.object.house'], ['bot.wizard.object.flat_or_house', 'bot.wizard.object.land'], ['bot.wizard.object.commercial'], ['bot.buttons.back', 'bot.wizard.cancel']],
    );

    expect(WizardHarness::filters())->toMatchArray(['deal' => 'sale', 'rooms_min' => null, 'rooms_max' => null]);
});

it('keeps object and rooms when the same deal is chosen again', function (): void {
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '2', 'bot.buttons.back', 'bot.buttons.back', 'bot.buttons.back');
    $chat->press('✅ 🔑 Снять надолго');

    expect(WizardHarness::state()?->step)->toBe('object')
        ->and(WizardHarness::filters())->toMatchArray(['types' => ['apartment'], 'rooms_min' => 2, 'rooms_max' => 2]);
});

it('answers a forged object of another deal or an unknown room code with the alert and changes nothing', function (string $deal, string $op): void {
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.'.$deal);
    $before = WizardHarness::filters();
    $sid = WizardHarness::store()->current()?->sid;
    $chat->pressData("k1:wz:{$sid}:{$op}")->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();

    expect(WizardHarness::filters())->toBe($before)
        ->and(WizardHarness::state()?->step)->toBe('object');
})->with([
    ['rent_long', 's2:ld'],
    ['rent_daily', 's2:ah'],
    ['rent_daily', 's2:cm'],
    ['sale', 's2:rm'],
    ['rent_long', 's2:zz'],
    ['sale', 's8:nf'],
    ['rent_long', 's9:xx'],
]);

it('resets the keys of a step that became hidden to their defaults', function (): void {
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '2', 'bot.buttons.back');
    WizardHarness::then($chat, 'bot.buttons.back', 'bot.wizard.object.commercial');

    expect(WizardHarness::filters())->toMatchArray(['types' => ['commercial'], 'rooms_min' => null, 'rooms_max' => null])
        ->and(WizardHarness::state()?->step)->toBe('area');

    $other = WizardHarness::drive($chat->as('B'), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно', 'Готово (0)', '✅ Не важно', '✅ Все объявления', 'bot.wizard.tenant.family', 'bot.wizard.pets.allowed');

    expect(WizardHarness::filters('B'))->toMatchArray(['tenant' => 'family', 'pets_only' => true]);

    WizardHarness::then($other);
    $state = WizardHarness::state('B');
    $conversation = WizardHarness::store('B')->current();
    $state->step = 'deal';
    $state->writeTo($conversation);
    WizardHarness::store('B')->update($conversation);
    $sid = $conversation->sid;
    $other->pressData("k1:wz:{$sid}:s1:sl");
    WizardHarness::skip($other);

    expect(WizardHarness::filters('B'))->toMatchArray(['deal' => 'sale', 'tenant' => null, 'pets' => false, 'pets_only' => false]);
});

it('keeps an object the new deal allows when the deal is edited, and resets budget and pets (edit mode, spec «Draft» and BR-BOT-045)', function (): void {
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '2', 'Готово (0)', 'до $600', '✅ Все объявления', '✅ Не важно', 'bot.wizard.pets.allowed');
    WizardHarness::editAt('deal');
    $sid = WizardHarness::store()->current()?->sid;
    $chat->pressData("k1:wz:{$sid}:s1:rd")->expectSilent();
    WizardHarness::skip($chat);

    expect(WizardHarness::state()?->step)->toBe(StepGraph::END)
        ->and(WizardHarness::filters())->toMatchArray(['deal' => 'rent_daily', 'types' => ['apartment'], 'rooms_min' => 2, 'rooms_max' => 2, 'price_max' => null, 'pets' => false, 'pets_only' => false]);
});

it('opens the object step when the edited deal does not allow the object, then returns with rooms «Не важно»', function (): void {
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.room', 'Готово (0)', '✅ Не важно', '✅ Все объявления', 'bot.wizard.tenant.family', '✅ Не важно');
    WizardHarness::editAt('deal');
    $sid = WizardHarness::store()->current()?->sid;
    $chat->pressData("k1:wz:{$sid}:s1:sl")->expectSilent();
    WizardHarness::skip($chat);

    expect(WizardHarness::state()?->step)->toBe('object')
        ->and(WizardHarness::lastKeyboard($chat)[0])->toBe(['Квартира', 'Дом']);

    WizardHarness::then($chat, 'bot.wizard.object.flat');

    expect(WizardHarness::state()?->step)->toBe(StepGraph::END)
        ->and(WizardHarness::filters())->toMatchArray(['deal' => 'sale', 'types' => ['apartment'], 'rooms_min' => null, 'rooms_max' => null, 'tenant' => null, 'price_max' => null]);
});

it('offers «🏗 Только новостройки» for sale and a flat (DEV-046)', function (): void {})->todo();
