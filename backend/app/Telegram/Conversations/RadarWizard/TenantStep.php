<?php

namespace App\Telegram\Conversations\RadarWizard;

use App\Enums\Deal;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;

/**
 * Step 7 — who will live (BOT-045, TXT-BOT-024, BTN-022): `s7:<fa, me, wo or any>` → `tenant` = `family`, `men`,
 * `women` or none, one per row, `Не важно` ticked by default. Shown for both rents, the legacy visibility (BR-BOT-037,
 * LB-BOT-030 kept; DEV-017 off). DEC-128: the tenant applies to daily rent too. The answer is kept in the state
 * (`WizardState::$tenant`) and ticked from there; `WizardRun::change()` hands it to the normaliser with every draft,
 * which keeps it for long rent only until WP-64 changes the shared rule. Next: the pets for long rent, the end for
 * daily rent.
 */
final class TenantStep implements Step
{
    public const array TENANTS = ['fa' => 'family', 'me' => 'men', 'wo' => 'women', 'any' => null];

    public function key(): string
    {
        return 'tenant';
    }

    public function ops(): array
    {
        return ['s7'];
    }

    public function isShown(WizardState $state): bool
    {
        return in_array($state->filters?->deal, [Deal::RentLong, Deal::RentDaily], true);
    }

    public function render(WizardState $state, WizardRun $run): StepView
    {
        $current = $state->tenant;
        $keyboard = InlineKeyboard::make();

        foreach (self::TENANTS as $code => $tenant) {
            $keyboard->row()->callback(BotText::plain('wizard.tenant.'.($tenant ?? 'any'), [], $run->locale), $run->data('s7', $code))->selected($tenant === $current);
        }

        return new StepView([BotText::get('wizard.tenant.question', [], $run->locale), BotText::get('wizard.tenant.hint', [], $run->locale)], $keyboard);
    }

    public function handle(string $op, ?string $value, WizardState $state, WizardRun $run): Transition
    {
        if ($op !== 's7' || $value === null || ! array_key_exists($value, self::TENANTS)) {
            return Transition::stale();
        }

        $state->tenant = self::TENANTS[$value];
        $run->change($state, static fn (array $draft): array => $draft);
        $state->answer('tenant');

        return Transition::next();
    }
}
