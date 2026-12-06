<?php

namespace App\Telegram\Conversations\RadarWizard;

/**
 * One step of the radar wizard (WP-54, "Engine"). `render()` draws the step from the state (it may record the lists a
 * press is resolved against: the cities, districts and presets it shows); `handle()` applies one operation of the step
 * (`s1:rl`, `ds:3`, …) and says where the wizard goes. An operation that is not the step's, or a value outside the
 * step's closed set, is `Transition::stale()`. The engine owns Back (`bk`) and Cancel (`cx`).
 *
 * Unlike the signature the specification names, both methods take the run (`WizardRun`): the locale, the reference
 * adapter, the normaliser and the callback data of the actor's wizard, so a step keeps no state of its own.
 */
interface Step
{
    public function key(): string;

    public function isShown(WizardState $state): bool;

    public function render(WizardState $state, WizardRun $run): StepView;

    public function handle(string $op, ?string $value, WizardState $state, WizardRun $run): Transition;
}
