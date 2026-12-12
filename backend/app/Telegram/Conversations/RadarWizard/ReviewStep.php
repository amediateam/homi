<?php

namespace App\Telegram\Conversations\RadarWizard;

use App\Enums\Deal;
use App\Enums\Tenant;
use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Search\FilterRejected;
use App\Services\Search\SearchFilters;
use App\Services\Sources\Data\FlowEstimate;
use App\Services\Sources\Data\FlowOption;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Keyboards\ReviewKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\FlowLine;
use App\Telegram\Rendering\RadarSummaryRenderer;
use Illuminate\Support\Facades\Config;

/**
 * The wizard's end step, the review (WP-54, BOT-047 … BOT-049; TXT-BOT-027 … TXT-BOT-032), in the order of `tb:458–470`:
 * the title, the summary rows (`RadarSummaryRenderer`, with the tenant the wizard keeps, DEC-128), the flow line of
 * the draft, «Это много» when the draft gives `review.too_broad_per_day` a day or more, TXT-BOT-030 when the base —
 * deal, object and city alone — gives at most `review.base_scarce_per_week` a week, the relax block, the closing.
 * The flow is asked on every render (fix of LB-BOT-005), through `WizardRun::flow()`; a source that is down leaves the
 * flow lines, the relax block and its buttons out, and the review can still be saved.
 *
 * Operations: `ed:<step>` opens a step the branch shows in place, as an `edit_step` that returns here, with a snapshot
 * Back restores (`WizardState::takeSnapshot()`); a step the branch does not show re-renders the review silently.
 * `rx:<position>` applies the option of the offered code at that position (`relaxCodes`): it is looked up again in the
 * flow of the current draft and its filters replace the draft through the normaliser; a position that was not offered,
 * or a code the source no longer offers, re-renders silently. The applied code is kept (`relaxed`) for the radar's
 * `relax_code`. `sv` is the engine's (`SaveRadar`).
 *
 * WP-55: the review of a typed or spoken query (`WizardState::$freeText`) is titled TXT-BOT-040 instead, and its first
 * render shows the parse notes (`WizardState::$notes`, TXT-BOT-041 and TXT-BOT-042) as one block after the summary rows.
 */
final class ReviewStep implements Step
{
    /** At most this many relax options are offered. */
    public const int RELAX_MAX = 3;

    /** Catalogue keys of codes the legacy bot named otherwise. */
    private const array ALIASES = ['agents' => 'with_agents'];

    public function key(): string
    {
        return StepGraph::END;
    }

    public function ops(): array
    {
        return ['ed', 'rx', 'sv'];
    }

    public function isShown(WizardState $state): bool
    {
        return true;
    }

    /** @throws SourceUnavailable */
    public function render(WizardState $state, WizardRun $run): StepView
    {
        $filters = $state->filters();
        $locale = $run->locale;
        $tenant = $state->tenant === null ? null : Tenant::tryFrom($state->tenant);
        $lines = [BotText::get($state->freeText ? 'freetext.review_title' : 'review.title', [], $locale), implode("\n", RadarSummaryRenderer::rows($filters, $locale, $run->reference, $tenant))];

        if ($state->notes !== []) {
            $lines[] = implode("\n", $state->notes);
        }

        $flow = $run->flow($filters);
        $options = [];

        if ($flow !== null) {
            $lines[] = FlowLine::for($flow->week, $locale, $flow->days);

            if ($flow->week / 7 >= Config::integer('bot.review.too_broad_per_day')) {
                $lines[] = BotText::get('review.too_broad', [], $locale);
            }

            $base = $run->flow($run->normalise(['city' => $filters->city, 'deal' => $filters->deal->value, 'types' => array_map(static fn ($type): string => $type->value, $filters->types)]));

            if ($base !== null && $base->week <= Config::integer('bot.review.base_scarce_per_week')) {
                $lines[] = BotText::choice('review.almost_nothing', $base->week, [], $locale);
            }

            $options = self::offered($flow, $filters);

            if ($options !== []) {
                $lines[] = implode("\n", [BotText::get('review.broaden_title', [], $locale), ...array_map(static fn (FlowOption $option): string => self::line($option, $locale), $options)]);
            }
        }

        $state->relaxCodes = array_map(static fn (FlowOption $option): string => $option->code, $options);
        $lines[] = BotText::get('review.closing', [], $locale);
        $keyboard = ReviewKeyboard::for(
            array_map(static fn (FlowOption $option): string => self::button($option, $locale), $options),
            array_map(static fn (Step $step): string => $step->key(), $run->graph->shown($state)),
            $locale,
            static fn (string $op, ?string $value): string => $run->data($op, $value),
        );

        return new StepView($lines, $keyboard, framed: false);
    }

    /**
     * @throws FilterRejected
     * @throws SourceUnavailable
     */
    public function handle(string $op, ?string $value, WizardState $state, WizardRun $run): Transition
    {
        return match ($op) {
            'ed' => $this->edit($value, $state, $run),
            'rx' => $this->relax($value, $state, $run),
            default => Transition::stale(),
        };
    }

    private function edit(?string $step, WizardState $state, WizardRun $run): Transition
    {
        $shown = array_map(static fn (Step $shown): string => $shown->key(), $run->graph->shown($state));

        if ($step === null || $state->mode !== 'create' || ! in_array($step, $shown, true)) {
            return Transition::stay();
        }

        $state->takeSnapshot();
        $state->mode = 'edit_step';
        $state->returnTo = StepGraph::END;

        return Transition::to($step);
    }

    /**
     * @throws FilterRejected
     * @throws SourceUnavailable
     */
    private function relax(?string $position, WizardState $state, WizardRun $run): Transition
    {
        $code = $position !== null && preg_match('/^\d$/D', $position) === 1 ? ($state->relaxCodes[(int) $position] ?? null) : null;
        $flow = $code === null ? null : $run->flow($state->filters());
        $option = null;

        foreach ($flow === null ? [] : self::offered($flow, $state->filters()) as $offered) {
            if ($offered->code === $code) {
                $option = $offered;

                break;
            }
        }

        if ($option === null) {
            return Transition::stay();
        }

        if ($option->filters->deal !== Deal::Sale) {
            $state->tenant = $option->filters->tenant->value
                ?? ($option->filters->deal === Deal::RentDaily && ! self::dropsTenantAlone($option->filters, $state->filters()) ? $state->tenant : null);
        }

        $run->change($state, static fn (array $draft): array => $option->filters->toArray());
        $state->relaxed = $option->code;

        return Transition::stay();
    }

    /**
     * Whether the option differs from the draft by the tenant alone (a relaxation of the tenant). Legacy's server keeps
     * the tenant for a long rent only (BR-API-029, Q-BOT-027), so its options for a daily rent may come without the
     * tenant although they relax something else; such an option keeps the wizard's tenant (DEC-128).
     */
    private static function dropsTenantAlone(SearchFilters $option, SearchFilters $draft): bool
    {
        return [...$option->toArray(), 'tenant' => null] === [...$draft->toArray(), 'tenant' => null];
    }

    /**
     * The options offered for the draft: each code once, none whose filters are the draft's (the canonical hash), at
     * most `RELAX_MAX`, in the source's order.
     *
     * @return list<FlowOption>
     */
    private static function offered(FlowEstimate $flow, SearchFilters $draft): array
    {
        $options = [];

        foreach ($flow->options as $option) {
            if (count($options) >= self::RELAX_MAX) {
                break;
            }

            if (isset($options[$option->code]) || $option->filters->canonicalHash() === $draft->canonicalHash()) {
                continue;
            }

            $options[$option->code] = $option;
        }

        return array_values($options);
    }

    private static function line(FlowOption $option, string $locale): string
    {
        $key = 'review.broaden_options.'.self::catalogueCode($option->code);
        $name = self::catalogueCode($option->code) !== null && BotText::has($key, $locale) ? BotText::plain($key, [], $locale) : $option->label;
        $flow = $option->count === null ? $option->rate : BotText::plain('review.broaden_flow.week', ['n' => (string) $option->count], $locale);

        return BotText::get('review.broaden_option', ['option' => $name, 'flow' => $flow], $locale);
    }

    private static function button(FlowOption $option, string $locale): string
    {
        $key = 'review.relax.'.self::catalogueCode($option->code);

        return self::catalogueCode($option->code) !== null && BotText::has($key, $locale) ? BotText::plain($key, [], $locale) : InlineKeyboard::SELECTED.$option->label;
    }

    /** The catalogue's name of a code, or null for a code no catalogue key can hold. */
    private static function catalogueCode(string $code): ?string
    {
        $code = self::ALIASES[$code] ?? $code;

        return preg_match('/^[a-z0-9_]{1,32}$/D', $code) === 1 ? $code : null;
    }
}
