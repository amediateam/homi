<?php

namespace App\Telegram\Conversations\RadarWizard;

use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;

/**
 * Step 6 — whose listings (BOT-044, TXT-BOT-023 with the hint of `tb:429`, BTN-021): `s6:<any, na or ow>` → `owner` =
 * `any`, `no_agents`, `owners`, one per row, `Все объявления` ticked by default. Next: the tenant for a rent, the end
 * for a sale.
 */
final class OwnerStep implements Step
{
    public const array OWNERS = ['any' => 'any', 'na' => 'no_agents', 'ow' => 'owners'];

    public function key(): string
    {
        return 'owner';
    }

    public function ops(): array
    {
        return ['s6'];
    }

    public function isShown(WizardState $state): bool
    {
        return true;
    }

    public function render(WizardState $state, WizardRun $run): StepView
    {
        $current = $state->filters()->owner->value;
        $keyboard = InlineKeyboard::make();

        foreach (self::OWNERS as $code => $owner) {
            $keyboard->row()->callback(BotText::plain('wizard.owner.'.$owner, [], $run->locale), $run->data('s6', $code))->selected($owner === $current);
        }

        return new StepView([BotText::get('wizard.owner.question', [], $run->locale), BotText::get('wizard.owner.hint', [], $run->locale)], $keyboard);
    }

    public function handle(string $op, ?string $value, WizardState $state, WizardRun $run): Transition
    {
        $owner = $op === 's6' && $value !== null ? (self::OWNERS[$value] ?? null) : null;

        if ($owner === null) {
            return Transition::stale();
        }

        $run->change($state, static fn (array $draft): array => [...$draft, 'owner' => $owner]);
        $state->answer('owner');

        return Transition::next();
    }
}
