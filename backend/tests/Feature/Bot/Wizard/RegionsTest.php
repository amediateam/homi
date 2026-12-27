<?php

use App\Telegram\Rendering\BotText;
use Laravel\Pennant\Feature;
use Tests\Support\Bot\WizardHarness;

/*
 * WP-97: the area and budget steps over HOMI's own reference data, with fifteen cities and regions.
 */

beforeEach(function (): void {
    WizardHarness::install();
    $this->artisan('reference:load')->assertSuccessful();
    Feature::globally()->activate('source.reference', ['everyone' => 'native']);
    Feature::globally()->activate('source.cities', ['everyone' => 'native']);
    Feature::flushCache();
});

it('puts a long list of cities two per row and names the chosen region in the hint', function (string $region): void {
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно');
    $rows = WizardHarness::lastKeyboard($chat);

    expect(array_slice($rows, 0, 2))->toBe([['✅ Ташкент', 'Ташкентская область'], ['Андижан', 'Андижанская область']])
        ->and($rows[7])->toBe(['Каракалпакстан']);

    $chat->press($region);
    WizardHarness::skip($chat);
    $chat->press('bot.buttons.back')->expectSilent()->expectEdit(['parts' => [
        ['bot.wizard.frame.step', ['n' => '4', 'm' => '8']], '🏠 Аренда · квартира', 'TXT-BOT-015', ['bot.wizard.area.hint_region', ['city' => $region]],
    ]]);

    $buttons = array_merge(...WizardHarness::lastKeyboard($chat));

    expect($buttons)->toContain("✅ {$region}", "✅ {$region} целиком")
        ->and(count($buttons))->toBeLessThanOrEqual(100);
})->with(['Ташкентская область', 'Самаркандская область', 'Каракалпакстан']);

it('ticks a town of a region', function (): void {
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно');
    $chat->press('Самаркандская область');
    WizardHarness::skip($chat);
    $chat->press('bot.buttons.back');
    WizardHarness::skip($chat);
    $chat->press('Самарканд');

    expect(WizardHarness::filters())->toMatchArray(['city' => 'samarkand_region', 'districts' => ['samarqand']]);
});

it('offers and accepts common budget presets in a region with no presets of its own', function (): void {
    $chat = WizardHarness::drive(conversation(), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ Не важно');
    $chat->press('Самаркандская область');
    WizardHarness::skip($chat);

    expect(WizardHarness::lastKeyboard($chat)[0])->toBe(['до $300', 'до $400', 'до $500']);

    $chat->press('до $400')->expectSilent();

    expect(WizardHarness::filters())->toMatchArray(['city' => 'samarkand_region', 'price_max' => 400])
        ->and(WizardHarness::state()?->step)->toBe('owner');
});

it('names Andijan, not Kokand, as the city without districts', function (string $locale, string $name): void {
    $chat = WizardHarness::drive(conversation('A', $locale), 'bot.wizard.deal.rent_long', 'bot.wizard.object.flat', '✅ '.BotText::plain('wizard.rooms.any', [], $locale));
    $chat->press($name);
    WizardHarness::skip($chat);
    $chat->press('bot.buttons.back');

    expect(WizardHarness::lastText($chat))->toContain(BotText::plain('wizard.area.hint_kokand', ['city' => $name], $locale));
})->with([['ru', 'Андижан'], ['uz', 'Andijon'], ['en', 'Andijan']]);
