<?php

namespace App\Telegram\Conversations\RadarWizard;

use App\Enums\Deal;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;

/**
 * Step 8 — pets (BOT-046, TXT-BOT-025 with its legacy `🆕` and the hint of `tb:449`, BTN-023), long rent only
 * (BR-BOT-038): `s8:<nf, al or any>` → `pets` true (`Не запрещены`), `pets_only` true (`Разрешены`) or both false
 * (`Не важно`, ticked by default). Next: the end.
 */
final class PetsStep implements Step
{
    /** Each option's `pets` and `pets_only`. */
    public const array PETS = ['nf' => [true, false], 'al' => [false, true], 'any' => [false, false]];

    private const array LABELS = ['nf' => 'not_forbidden', 'al' => 'allowed', 'any' => 'any'];

    public function key(): string
    {
        return 'pets';
    }

    public function ops(): array
    {
        return ['s8'];
    }

    public function isShown(WizardState $state): bool
    {
        return $state->filters?->deal === Deal::RentLong;
    }

    public function render(WizardState $state, WizardRun $run): StepView
    {
        $filters = $state->filters();
        $keyboard = InlineKeyboard::make();

        foreach (self::PETS as $code => $pets) {
            $keyboard->row()->callback(BotText::plain('wizard.pets.'.self::LABELS[$code], [], $run->locale), $run->data('s8', $code))->selected($pets === [$filters->pets, $filters->petsOnly]);
        }

        return new StepView([BotText::get('wizard.pets.question', [], $run->locale), BotText::get('wizard.pets.hint', [], $run->locale)], $keyboard);
    }

    public function handle(string $op, ?string $value, WizardState $state, WizardRun $run): Transition
    {
        if ($op !== 's8' || $value === null || ! isset(self::PETS[$value])) {
            return Transition::stale();
        }

        [$pets, $petsOnly] = self::PETS[$value];
        $run->change($state, static fn (array $draft): array => [...$draft, 'pets' => $pets, 'pets_only' => $petsOnly]);
        $state->answer('pets');

        return Transition::next();
    }
}
