<?php

namespace App\Telegram\Conversations\RadarWizard;

use App\Enums\Deal;
use App\Enums\PropertyType;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Keyboards\BudgetKeyboard;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotFormat;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\CityNames;

/**
 * Step 5 — the budget (BOT-041; TXT-BOT-018 … TXT-BOT-020; keyboard `BudgetKeyboard`), in whole USD (`bot.dev006`,
 * the user's currency, is off and needs the filter contract to carry a currency):
 *
 * - the question by deal; the median line `<Город>: половина квартир — до $<N>[ в месяц]` when the city statistics
 *   have a typical price for the city and deal, never for daily rent; the paragraph of TXT-BOT-020 and the toggle
 *   `📊 Не дороже рынка` together, where `WizardReference::belowMedianAvailable()` offers them (BR-BOT-032);
 * - a preset (`s5:<amount>`, one of the presets the step rendered) or `Не важно` (`s5:any`) sets or clears
 *   `price_max` and goes on; the toggle (`bm`) stays on the step and survives a later preset (BR-BOT-034);
 * - `✍️ Своя сумма` (`am`) replaces the message with the prompt TXT-BOT-021 and Back · Cancel and sets the awaited
 *   input `amount` (BR-BOT-051), read by `TypedAmountInput`; Back on the prompt returns here.
 *
 * A city without presets shows only `✍️ Своя сумма` and `Не важно`. Presets are per city and deal (Q-BOT-044).
 */
final class BudgetStep implements Step
{
    public function key(): string
    {
        return 'budget';
    }

    public function ops(): array
    {
        return ['s5', 'bm', 'am'];
    }

    public function isShown(WizardState $state): bool
    {
        return true;
    }

    public function render(WizardState $state, WizardRun $run): StepView
    {
        if ($state->awaiting === 'amount') {
            return new StepView([BotText::get('wizard.amount.prompt', [], $run->locale)], InlineKeyboard::make(), framed: false);
        }

        $filters = $state->filters();
        $deal = $filters->deal->value;
        $presets = $run->reference->presets($filters->city, $deal);
        $offered = $this->belowMedianOffered($state, $run);
        $state->presets = $presets;
        $lines = [BotText::get('wizard.budget.question.'.$deal, [], $run->locale)];
        $typical = $filters->deal === Deal::RentDaily ? null : $run->reference->typicalPrice($filters->city, $deal);

        if ($typical !== null) {
            $city = $run->reference->city($filters->city);
            $lines[] = BotText::get($filters->deal === Deal::Sale ? 'wizard.budget.median_total' : 'wizard.budget.median_month', [
                'city' => CityNames::name($filters->city, $city->name ?? $filters->city, $run->locale),
                'price' => BotFormat::money($typical, $run->locale),
            ], $run->locale);
        }

        if ($offered) {
            $lines[] = BotText::get('wizard.budget.below_market_hint', [], $run->locale);
        }

        return new StepView($lines, BudgetKeyboard::for($presets, $filters->priceMax, $offered, $filters->belowMedian, $run->locale, $run->data(...)));
    }

    public function handle(string $op, ?string $value, WizardState $state, WizardRun $run): Transition
    {
        if ($state->awaiting !== null) {
            return $state->awaiting === 'amount' && $op === 'am' && $value === null ? Transition::stay() : Transition::stale();
        }

        if ($op === 's5' && $value === 'any') {
            $run->change($state, static fn (array $draft): array => [...$draft, 'price_max' => null]);
            $state->answer('budget');

            return Transition::next();
        }

        if ($op === 's5') {
            $amount = $value === null ? null : CallbackCodec::fromBase36($value);

            if ($amount === null || ! in_array($amount, $state->presets, true)) {
                return Transition::stale();
            }

            $run->change($state, static fn (array $draft): array => [...$draft, 'price_max' => $amount]);
            $state->answer('budget');

            return Transition::next();
        }

        if ($op === 'bm' && $value === null && $this->belowMedianOffered($state, $run)) {
            $run->change($state, static fn (array $draft): array => [...$draft, 'below_median' => $draft['below_median'] !== true]);

            return Transition::stay();
        }

        if ($op === 'am' && $value === null) {
            $state->awaiting = 'amount';

            return Transition::stay();
        }

        return Transition::stale();
    }

    private function belowMedianOffered(WizardState $state, WizardRun $run): bool
    {
        $filters = $state->filters();

        return $run->reference->belowMedianAvailable($filters->city, $filters->deal->value, array_map(static fn (PropertyType $type): string => $type->value, $filters->types));
    }
}
