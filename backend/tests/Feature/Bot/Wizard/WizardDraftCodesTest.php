<?php

use Tests\Support\Bot\WizardHarness;

/*
 * WP-54 fix round, item 3: the reference codes of the legacy driver pass through unchanged (Q-API-012), while the
 * conversation store takes only `[A-Za-z0-9_-]{1,32}` without nine digits in a row. No reference code may make the
 * store refuse a write: the draft keeps what it needs in a form the store takes, and a press is resolved against the
 * reference data again.
 */

beforeEach(function (): void {
    $this->reference = WizardHarness::install();
    $this->reference->extra = ['tashkent' => [
        ['code' => str_repeat('long_district_code_', 2).'xy', 'name' => 'Аа длинный код'],
        ['code' => 'district_123456789', 'name' => 'Аб девять цифр'],
        ['code' => 'old.town', 'name' => 'Ав с точкой'],
    ]];
});

it('ticks districts with a 40-character code, nine digits and a dot, and carries them to the budget step', function (): void {
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно');
    WizardHarness::then($chat, 'Аа длинный код', 'Аб девять цифр', 'Ав с точкой');

    expect(WizardHarness::lastKeyboard($chat)[12])->toBe(['Ташкент целиком', 'Готово (3)']);

    WizardHarness::then($chat, 'Готово (3)', '✍️ Своя сумма');
    $chat->send('650');
    WizardHarness::skip($chat);

    expect(WizardHarness::filters()['districts'])->toEqualCanonicalizing(['long_district_code_long_district_code_xy', 'district_123456789', 'old.town'])
        ->and(WizardHarness::filters()['price_max'])->toBe(650)
        ->and(WizardHarness::state()?->step)->toBe('owner');
});

it('starts the wizard in a default city whose code the store would refuse', function (): void {
    $this->reference->extra = [];
    $this->reference->cityCodes = ['tashkent' => 'city.tashkent_123456789_with_a_long_tail'];
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно');
    WizardHarness::then($chat, 'Готово (0)');

    expect(WizardHarness::filters()['city'])->toBe('city.tashkent_123456789_with_a_long_tail')
        ->and(WizardHarness::state()?->step)->toBe('budget');
});
