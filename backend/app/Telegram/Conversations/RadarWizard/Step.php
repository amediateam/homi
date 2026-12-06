<?php

namespace App\Telegram\Conversations\RadarWizard;

/**
 * One step of the radar wizard (WP-54, "Engine"). `render()` draws the step from the state (it may record the lists a
 * press is resolved against: the cities, districts and presets it shows); `handle()` applies one operation of the step
 * (`s1:rl`, `ds:3`, …) and says where the wizard goes; a value outside the step's closed set is `Transition::stale()`.
 * `ops()` names the operations the step's buttons carry: the engine hands a step only its own, answers an operation of
 * another shown step (a double tap on a button the step already left) by re-rendering the current step silently, and
 * anything else as outdated. The engine owns Back (`bk`) and Cancel (`cx`).
 *
 * Unlike the signature the specification names, both methods take the run (`WizardRun`): the locale, the reference
 * adapter, the normaliser and the callback data of the actor's wizard, so a step keeps no state of its own.
 */
interface Step
{
    public function key(): string;

    /** @return list<string> the operations of the step's buttons */
    public function ops(): array;

    public function isShown(WizardState $state): bool;

    public function render(WizardState $state, WizardRun $run): StepView;

    public function handle(string $op, ?string $value, WizardState $state, WizardRun $run): Transition;
}
