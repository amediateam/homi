<?php

namespace Tests\Support\Bot;

use App\Telegram\Conversations\RadarWizard\Step;
use App\Telegram\Conversations\RadarWizard\StepGraph;
use App\Telegram\Conversations\RadarWizard\StepView;
use App\Telegram\Conversations\RadarWizard\Transition;
use App\Telegram\Conversations\RadarWizard\WizardRun;
use App\Telegram\Conversations\RadarWizard\WizardState;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;

/** The test-only end step (WP-54 step 9): proves a branch reached "after the last step" and shows the draft. */
final class WizardEndProbe implements Step
{
    public function key(): string
    {
        return StepGraph::END;
    }

    public function ops(): array
    {
        return [];
    }

    public function isShown(WizardState $state): bool
    {
        return true;
    }

    public function render(WizardState $state, WizardRun $run): StepView
    {
        return new StepView([WizardHarness::endText($state->filters())], InlineKeyboard::make()->callback(BotText::plain('wizard.cancel', [], $run->locale), $run->data('cx')));
    }

    public function handle(string $op, ?string $value, WizardState $state, WizardRun $run): Transition
    {
        return Transition::stale();
    }
}
