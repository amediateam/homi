<?php

use App\Telegram\Rendering\BotFormat;
use App\Telegram\Rendering\BotText;
use Tests\Support\Bot\Conversation;
use Tests\Support\Bot\WizardHarness;

/*
 * WP-54 step 6, feature test 4: the budget step (BOT-041). The question per deal, the median line and the «Не дороже
 * рынка» toggle per city of the fixture, the presets stored with the rendered step, `Не важно`, a forged amount, a city
 * without presets. DEV-006 is `todo`.
 */

beforeEach(function (): void {
    WizardHarness::install();
});

/** The wizard on the budget step of a deal and city: the flat (or the room for daily rent), any rooms, the city. */
function budgetStep(string $deal, string $city, string $locale = 'ru'): Conversation
{
    $presses = $deal === 'rent_daily'
        ? ['bot.wizard.deal.rent_daily', 'bot.wizard.object.room']
        : ['bot.wizard.deal.'.$deal, 'bot.wizard.object.flat', '✅ '.BotText::plain('wizard.rooms.any', [], $locale)];
    $chat = WizardHarness::drive(conversation('A', $locale), ...$presses);

    return WizardHarness::then($chat, $city === 'Ташкент' ? BotText::plain('wizard.area.done', ['n' => '0'], $locale) : $city);
}

/** The preset labels of the amounts in ru. */
function presetLabels(array $amounts): array
{
    return array_map(static fn (int $amount): string => 'до '.BotFormat::money($amount, 'ru'), $amounts);
}

it('asks per deal, with the median line and the toggle where the fixture city has them', function (string $deal, string $city, ?string $median, bool $toggle): void {
    $chat = budgetStep($deal, $city);
    $text = WizardHarness::lastText($chat);
    $labels = array_merge(...WizardHarness::lastKeyboard($chat));

    expect($text)->toContain(BotText::plain('wizard.budget.question.'.$deal, [], 'ru'))
        ->and(str_contains($text, 'половина квартир'))->toBe($median !== null)
        ->and(str_contains($text, '«Не дороже рынка»'))->toBe($toggle)
        ->and(in_array('📊 Не дороже рынка', $labels, true))->toBe($toggle);

    if ($median !== null) {
        expect($text)->toContain($median);
    }
})->with([
    'Tashkent, long rent' => ['rent_long', 'Ташкент', 'Ташкент: половина квартир — до $700 в месяц', true],
    'Tashkent, sale' => ['sale', 'Ташкент', 'Ташкент: половина квартир — до $94 000', true],
    'Tashkent, daily rent' => ['rent_daily', 'Ташкент', null, false],
    'region, long rent' => ['rent_long', 'Ташкентская область', 'Ташкентская область: половина квартир — до $250 в месяц', true],
    'region, sale' => ['sale', 'Ташкентская область', null, true],
    'Andijan, long rent' => ['rent_long', 'Андижан', 'Андижан: половина квартир — до $300 в месяц', false],
    'Fergana, long rent' => ['rent_long', 'Фергана', 'Фергана: половина квартир — до $250 в месяц', false],
    'Kokand, long rent' => ['rent_long', 'Коканд', 'Коканд: половина квартир — до $240 в месяц', false],
]);

it('lays out the presets three per row, then «✍️ Своя сумма» · «✅ Не важно», then the toggle, then Back · Cancel', function (): void {
    $chat = budgetStep('rent_long', 'Ташкент');
    $presets = presetLabels([300, 400, 500, 600, 800, 1000, 1500]);

    expect(WizardHarness::lastKeyboard($chat))->toBe([
        array_slice($presets, 0, 3),
        array_slice($presets, 3, 3),
        array_slice($presets, 6),
        ['✍️ Своя сумма', '✅ Не важно'],
        ['📊 Не дороже рынка'],
        ['◀️ Назад', '✖️ Отмена'],
    ]);
});

it('keeps the toggle on the step with ✅, and a preset then goes to step 6 with price_max and below_median', function (): void {
    $chat = budgetStep('rent_long', 'Ташкент');
    $chat->press('📊 Не дороже рынка')->expectSilent();
    $chat->expectEdit(['parts' => [
        ['bot.wizard.frame.step', ['n' => '5', 'm' => '8']], '🏠 Аренда · квартира', 'TXT-BOT-018',
        ['bot.wizard.budget.median_month', ['city' => 'Ташкент', 'price' => '$700']], 'TXT-BOT-020',
    ]]);

    expect(WizardHarness::lastKeyboard($chat)[4])->toBe(['✅ 📊 Не дороже рынка'])
        ->and(WizardHarness::state()?->step)->toBe('budget');

    $chat->press(presetLabels([600])[0])->expectSilent()->expectEdit(
        ['parts' => [['bot.wizard.frame.step', ['n' => '6', 'm' => '8']], '🏠 Аренда · квартира', 'TXT-BOT-023', 'bot.wizard.owner.hint']],
        [['✅ Все объявления'], ['bot.wizard.owner.no_agents'], ['bot.wizard.owner.owners'], ['bot.buttons.back', 'bot.wizard.cancel']],
    );

    expect(WizardHarness::filters())->toMatchArray(['price_max' => 600, 'below_median' => true]);

    $chat->press('bot.buttons.back');
    WizardHarness::skip($chat);

    expect(WizardHarness::lastKeyboard($chat)[1][0])->toBe('✅ '.presetLabels([600])[0])
        ->and(WizardHarness::lastKeyboard($chat)[3])->toBe(['✍️ Своя сумма', 'Не важно'])
        ->and(WizardHarness::lastKeyboard($chat)[4])->toBe(['✅ 📊 Не дороже рынка']);
});

it('clears the budget with «Не важно» and goes on', function (): void {
    $chat = budgetStep('rent_long', 'Ташкент');
    $chat->press(presetLabels([500])[0]);
    WizardHarness::skip($chat);
    $chat->press('bot.buttons.back');
    WizardHarness::skip($chat);
    $chat->press('Не важно');

    expect(WizardHarness::filters())->toMatchArray(['price_max' => null])
        ->and(WizardHarness::state()?->step)->toBe('owner');
});

it('answers a forged amount, a toggle that is not offered or an unknown operation with the alert', function (string $deal, string $op): void {
    $chat = budgetStep($deal, 'Ташкент');
    $before = WizardHarness::filters();
    $sid = WizardHarness::store()->current()?->sid;
    $chat->pressData("k1:wz:{$sid}:{$op}")->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();

    expect(WizardHarness::filters())->toBe($before)
        ->and(WizardHarness::state()?->step)->toBe('budget');
})->with([
    'an amount not among the presets' => ['rent_long', 's5:'.base_convert('650', 10, 36)],
    'a preset of another deal' => ['rent_long', 's5:'.base_convert('40000', 10, 36)],
    'a value that is no number' => ['rent_long', 's5:-1'],
    'the toggle on daily rent' => ['rent_daily', 'bm'],
    'the toggle with a value' => ['rent_long', 'bm:1'],
    'a pets press on sale' => ['sale', 's8:al'],
]);

it('offers the common daily presets when a region only has long-term presets', function (): void {
    $chat = budgetStep('rent_daily', 'Ташкентская область');

    expect(WizardHarness::lastKeyboard($chat))->toBe([
        presetLabels([30, 50, 80]),
        presetLabels([120]),
        ['✍️ Своя сумма', '✅ Не важно'],
        ['◀️ Назад', '✖️ Отмена'],
    ]);
});

it('formats the presets for the locale', function (): void {
    $chat = budgetStep('sale', 'Ташкент', 'en');

    expect(WizardHarness::lastKeyboard($chat)[0])->toBe(['up to $40,000', 'up to $60,000', 'up to $80,000']);
});

it('keeps the presets and the typed amount in soʻm for a UZS user (DEV-006)', function (): void {})->todo();

it('re-renders the budget step silently for a press of another shown step, its value unchecked, and changes nothing', function (string $op): void {
    $chat = budgetStep('rent_long', 'Ташкент');
    $before = WizardHarness::store()->current()?->toArray();
    $sid = WizardHarness::store()->current()?->sid;
    $this->travel(2)->seconds();
    $chat->pressData("k1:wz:{$sid}:{$op}")->expectSilent();
    WizardHarness::skip($chat);

    expect(WizardHarness::store()->current()?->toArray())->toBe($before)
        ->and(WizardHarness::lastKeyboard($chat)[3])->toBe(['✍️ Своя сумма', '✅ Не важно']);
})->with(['s6:ow', 's1:xx', 's3:2', 'dn', 's7:fa']);
