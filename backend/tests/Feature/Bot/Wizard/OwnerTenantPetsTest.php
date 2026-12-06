<?php

use App\Telegram\Conversations\RadarWizard\StepGraph;
use Tests\Support\Bot\Conversation;
use Tests\Support\Bot\WizardHarness;

/*
 * WP-54 step 8, feature test 6, and step 9: the owner, tenant and pets steps (BOT-044 … BOT-046), and the three deal
 * branches reaching the test-only end step after their last shown step.
 */

beforeEach(function (): void {
    WizardHarness::install();
});

/** The wizard on the owner step of a deal in Tashkent: a flat (a room for daily rent), any rooms, any budget. */
function ownerStep(string $deal): Conversation
{
    $presses = match ($deal) {
        'rent_daily' => ['bot.wizard.deal.rent_daily', 'bot.wizard.object.room', 'Готово (0)', '✅ Не важно'],
        default => ['bot.wizard.deal.'.$deal, 'bot.wizard.object.flat', '✅ Не важно', 'Готово (0)', '✅ Не важно'],
    };

    return WizardHarness::drive(conversation(), ...$presses);
}

it('labels the three steps with their hints and ticks the defaults', function (): void {
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно', 'Готово (0)');
    $chat->press('✅ Не важно')->expectSilent()->expectEdit(
        ['parts' => [['bot.wizard.frame.step', ['n' => '6', 'm' => '8']], '🏠 Аренда · квартира', 'bot.wizard.owner.question', 'bot.wizard.owner.hint']],
        [['✅ Все объявления'], ['Без риелторов'], ['Только хозяева'], ['bot.buttons.back', 'bot.wizard.cancel']],
    );
    $chat->press('✅ Все объявления')->expectSilent()->expectEdit(
        ['parts' => [['bot.wizard.frame.step', ['n' => '7', 'm' => '8']], '🏠 Аренда · квартира', 'bot.wizard.tenant.question', 'bot.wizard.tenant.hint']],
        [['bot.wizard.tenant.family'], ['bot.wizard.tenant.men'], ['bot.wizard.tenant.women'], ['✅ Не важно'], ['bot.buttons.back', 'bot.wizard.cancel']],
    );
    $chat->press('✅ Не важно')->expectSilent()->expectEdit(
        ['parts' => [['bot.wizard.frame.step', ['n' => '8', 'm' => '8']], '🏠 Аренда · квартира', 'bot.wizard.pets.question', 'bot.wizard.pets.hint']],
        [['bot.wizard.pets.not_forbidden'], ['bot.wizard.pets.allowed'], ['✅ Не важно'], ['bot.buttons.back', 'bot.wizard.cancel']],
    );
});

it('runs rent_long through owner, tenant and pets to the end with the choices in the draft', function (): void {
    $chat = ownerStep('rent_long');
    WizardHarness::then($chat, 'Без риелторов', 'bot.wizard.tenant.family');
    $chat->press('bot.wizard.pets.allowed')->expectSilent();
    $chat->expectEdit(WizardHarness::endText(WizardHarness::state()->filters()), [['bot.wizard.cancel']]);

    expect(WizardHarness::state()?->step)->toBe('review')
        ->and(WizardHarness::filters())->toMatchArray([
            'deal' => 'rent_long', 'types' => ['apartment'], 'city' => 'tashkent', 'owner' => 'no_agents', 'tenant' => 'family',
            'pets' => false, 'pets_only' => true,
        ]);
});

it('sets pets only for «Не запрещены», pets_only only for «Разрешены», neither for «Не важно»', function (string $label, bool $pets, bool $only): void {
    $chat = ownerStep('rent_long');
    WizardHarness::then($chat, '✅ Все объявления', '✅ Не важно', $label);

    expect(WizardHarness::filters())->toMatchArray(['pets' => $pets, 'pets_only' => $only]);
})->with([
    ['bot.wizard.pets.not_forbidden', true, false],
    ['bot.wizard.pets.allowed', false, true],
    ['✅ Не важно', false, false],
]);

it('ends rent_daily after the tenant step, its value kept by the shared rule (LB-BOT-030, DEC-128)', function (): void {
    $chat = ownerStep('rent_daily');

    expect(WizardHarness::lastText($chat))->toContain('шаг 5 из 6');

    WizardHarness::then($chat, 'Только хозяева');

    expect(WizardHarness::lastText($chat))->toContain('шаг 6 из 6');

    $chat->press('bot.wizard.tenant.women')->expectSilent();
    $chat->expectEdit(WizardHarness::endText(WizardHarness::state()->filters()));

    expect(WizardHarness::state()?->step)->toBe('review')
        ->and(WizardHarness::state()?->tenant)->toBe('women')
        ->and(WizardHarness::filters())->toMatchArray(['deal' => 'rent_daily', 'types' => ['room'], 'owner' => 'owners', 'tenant' => 'women', 'pets' => false]);
});

it('ticks the daily-rent tenant the draft carries when the step is shown again (DEC-128)', function (): void {
    $chat = ownerStep('rent_daily');
    WizardHarness::then($chat, '✅ Все объявления', 'bot.wizard.tenant.men');
    WizardHarness::editAt('tenant');
    $sid = WizardHarness::store()->current()?->sid;
    $chat->pressData("k1:wz:{$sid}:s6:any")->expectSilent();
    WizardHarness::skip($chat);

    expect(WizardHarness::lastKeyboard($chat)[1])->toBe(['✅ 👨 Парень / парни'])
        ->and(WizardHarness::lastKeyboard($chat)[3])->toBe(['Не важно']);
});

it('keeps tenant in the normalised filters of daily rent (DEC-128, WP-64)', function (): void {
    $chat = ownerStep('rent_daily');
    WizardHarness::then($chat, '✅ Все объявления', 'bot.wizard.tenant.family');

    expect(WizardHarness::state()?->step)->toBe('review')
        ->and(WizardHarness::filters())->toMatchArray(['deal' => 'rent_daily', 'tenant' => 'family', 'pets' => false, 'pets_only' => false]);
});

it('ends sale after the owner step', function (): void {
    $chat = ownerStep('sale');

    expect(WizardHarness::lastText($chat))->toContain('шаг 6 из 6');

    $chat->press('Только хозяева')->expectSilent();
    $chat->expectEdit(WizardHarness::endText(WizardHarness::state()->filters()));

    expect(WizardHarness::state()?->step)->toBe('review')
        ->and(WizardHarness::filters())->toMatchArray(['deal' => 'sale', 'types' => ['apartment'], 'owner' => 'owners', 'tenant' => null]);
});

it('reaches the end with the defaults right after the last shown step of each branch (step 9)', function (string $deal, string $last, int $presses): void {
    $chat = ownerStep($deal);
    WizardHarness::then($chat, ...array_slice(['✅ Все объявления', '✅ Не важно', '✅ Не важно'], 0, $presses - 1));

    expect(WizardHarness::state()?->step)->toBe($last);

    WizardHarness::then($chat, ['✅ Все объявления', '✅ Не важно', '✅ Не важно'][$presses - 1]);
    $state = WizardHarness::state();

    expect($state?->step)->toBe(StepGraph::END)
        ->and(app(StepGraph::class)->previous($state, StepGraph::END))->toBe($last)
        ->and(WizardHarness::lastText($chat))->toBe(WizardHarness::endText($state->filters()));
})->with([['rent_long', 'pets', 3], ['rent_daily', 'tenant', 2], ['sale', 'owner', 1]]);

it('answers a forged pets press under sale, a tenant press on the owner step or an unknown owner with the alert', function (string $deal, string $op): void {
    $chat = ownerStep($deal);
    $before = WizardHarness::filters();
    $sid = WizardHarness::store()->current()?->sid;
    $chat->pressData("k1:wz:{$sid}:{$op}")->expectAlert('TXT-BOT-039')->expectKeyboardRemoved();

    expect(WizardHarness::filters())->toBe($before)
        ->and(WizardHarness::state()?->step)->toBe('owner');
})->with([['sale', 's8:al'], ['sale', 's7:fa'], ['rent_long', 's6:xx'], ['rent_long', 's6'], ['sale', 's6:ow:1']]);
