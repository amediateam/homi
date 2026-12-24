<?php

namespace App\Telegram\Conversations\RadarWizard;

use App\Enums\Tenant;
use App\Exceptions\Sources\SourceUnavailable;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\RadarSummaryRenderer;

/**
 * The edit screen of a saved radar (WP-55; BOT-066, TXT-BOT-033, BTN-055, BTN-056), a screen of the step graph under
 * `edit_screen` — the step `edit_radar` returns to: `Радар — что изменить?`, the summary rows of the draft (with the
 * extra-filters line for a radar made in the Mini App), why the city is another one when the radar's own left the
 * reference data (`radar.retired.city`), the notices of `WizardState::$retired`, the `✏️` buttons of the steps the
 * branch shows two per row (`ed:<step>`, the review's labels), then `✅ Сохранить` (`sv`, style `primary`) · `✖️ Отмена` (`cx`). Unnumbered and
 * without a frame; the engine adds nothing to its keyboard.
 *
 * `ed:<step>` opens that step in place with the header `Изменение радара · шаг N из M` and the current value ticked;
 * the draft is remembered first (`WizardState::takeSnapshot()`), so `◀️ Назад` from the step restores it, and a choice
 * returns here (BR-BOT-069). A step the branch does not show re-renders the screen silently. `sv` is the engine's: it
 * goes to `SaveRadar`, which hands a `WizardEdit` to `RadarEdit::save()`. Keys the wizard has no step for (`price_min`,
 * `polygon`, `renovation`, floors, area, `market`, `appliances`, `posted_days`, …) stay in the draft as they were.
 */
final class EditScreenStep implements Step
{
    public const string KEY = 'edit_screen';

    public function key(): string
    {
        return self::KEY;
    }

    public function ops(): array
    {
        return ['ed', 'sv'];
    }

    /** Never part of the branch: reached only as the step an edit returns to. */
    public function isShown(WizardState $state): bool
    {
        return false;
    }

    /** @throws SourceUnavailable */
    public function render(WizardState $state, WizardRun $run): StepView
    {
        $locale = $run->locale;
        $tenant = $state->tenant === null ? null : Tenant::tryFrom($state->tenant);
        $lines = [
            BotText::get('radar.edit_title', [], $locale),
            implode("\n", RadarSummaryRenderer::rows($state->filters(), $locale, $run->reference, $tenant)),
            ...($state->cityReplaced ? [BotText::get('radar.retired.city', [], $locale)] : []),
            ...array_map(static fn (string $notice) => BotText::get('radar.retired.'.$notice, [], $locale), $state->retired),
        ];
        $keyboard = InlineKeyboard::make()->maxPerRow(2);

        foreach ($run->graph->shown($state) as $step) {
            $keyboard->callback(BotText::plain('review.edit.'.$step->key(), [], $locale), $run->data('ed', $step->key()));
        }

        $keyboard->row()
            ->callback(BotText::plain('radar.edit_save', [], $locale), $run->data('sv'))->primary()
            ->callback(BotText::plain('wizard.cancel', [], $locale), $run->data('cx'));

        return new StepView($lines, $keyboard, framed: false);
    }

    public function handle(string $op, ?string $value, WizardState $state, WizardRun $run): Transition
    {
        if ($op !== 'ed') {
            return Transition::stale();
        }

        $shown = array_map(static fn (Step $step): string => $step->key(), $run->graph->shown($state));

        if ($value === null || $state->mode !== 'edit_radar' || ! in_array($value, $shown, true)) {
            return Transition::stay();
        }

        $state->takeSnapshot();

        return Transition::to($value);
    }
}
