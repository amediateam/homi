<?php

namespace App\Telegram\Conversations\RadarWizard;

use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;

/**
 * Step 1 — the deal (BOT-037, TXT-BOT-012, BTN-006 … BTN-008): `s1:<rl, rd or sl>`, one button per row, the chosen
 * deal ticked once the user answered. The first choice starts the draft in the default city; a different deal later
 * clears the object, the rooms and the budget — both ends: a `price_min` of a radar made in the Mini App is a price of
 * the old deal too (WP-55) — (the object list and the presets are the deal's own; BR-BOT-045, BR-APP-002), the
 * normaliser drops what the new deal does not have.
 */
final class DealStep implements Step
{
    public const array DEALS = ['rl' => 'rent_long', 'rd' => 'rent_daily', 'sl' => 'sale'];

    public function key(): string
    {
        return 'deal';
    }

    public function ops(): array
    {
        return ['s1'];
    }

    public function isShown(WizardState $state): bool
    {
        return true;
    }

    public function render(WizardState $state, WizardRun $run): StepView
    {
        $keyboard = InlineKeyboard::make();
        $current = $state->isAnswered('deal') ? $state->filters?->deal->value : null;

        foreach (self::DEALS as $code => $deal) {
            $keyboard->row()->callback(BotText::plain('wizard.deal.'.$deal, [], $run->locale), $run->data('s1', $code))->selected($deal === $current);
        }

        return new StepView([BotText::get('wizard.deal.question', [], $run->locale)], $keyboard);
    }

    public function handle(string $op, ?string $value, WizardState $state, WizardRun $run): Transition
    {
        $deal = $op === 's1' && $value !== null ? (self::DEALS[$value] ?? null) : null;

        if ($deal === null) {
            return Transition::stale();
        }

        if ($state->filters === null) {
            $run->change($state, static fn (array $filters): array => [...$filters, 'deal' => $deal]);
        } elseif ($state->filters->deal->value !== $deal) {
            $keep = $state->mode !== 'create'
                && $state->isAnswered('object')
                && ObjectStep::allows($deal, array_map(static fn ($type): string => $type->value, $state->filters->types));
            $run->change($state, static fn (array $filters): array => [
                ...$filters, 'deal' => $deal, 'price_min' => null, 'price_max' => null, 'below_median' => false,
                ...($keep ? [] : ['types' => [], 'rooms_min' => null, 'rooms_max' => null]),
            ]);
            $state->unanswer('budget', ...($keep ? [] : ['object', 'rooms']));
            $state->answer('deal');

            return $state->mode !== 'create' && ! $keep ? Transition::to('object') : Transition::next();
        }

        $state->answer('deal');

        return Transition::next();
    }
}
