<?php

namespace App\Telegram\Conversations\RadarWizard;

use LogicException;

/**
 * The ordered steps of the radar wizard and their visibility (WP-54, "Step graph and numbering"): deal, object, rooms
 * (flats, houses or both, BR-BOT-022), area, budget, owner, tenant (both rents, BR-BOT-037), pets (long rent,
 * BR-BOT-038), then the end step — the review of part B, under the key `review`. N and M of the header count the shown
 * steps of the branch (fix of LB-BOT-015 and LB-BOT-016); before a deal is chosen there is no total. The end step is
 * not numbered. Bound in the container by `TelegramServiceProvider`; part A has no end step (the wizard has no entry
 * yet), and the tests give it one.
 *
 * WP-55 adds the screens: unnumbered steps outside the branch that a mode returns to, reached only by `Transition::to()`
 * — the edit screen of a saved radar (`EditScreenStep`, key `edit_screen`, the `returnTo` of `edit_radar`). `wizard()`
 * always registers it, so every graph — the tests' too — can run an edit.
 */
final class StepGraph
{
    public const string END = 'review';

    /** @var array<string, Step> */
    private array $steps = [];

    /** @var array<string, Step> */
    private array $screens = [];

    /**
     * @param  list<Step>  $steps
     * @param  list<Step>  $screens  unnumbered steps outside the branch (WP-55: the edit screen)
     */
    public function __construct(array $steps, private readonly ?Step $end = null, array $screens = [])
    {
        foreach ($steps as $step) {
            if (isset($this->steps[$step->key()]) || $step->key() === self::END) {
                throw new LogicException("The wizard step {$step->key()} is registered twice.");
            }

            $this->steps[$step->key()] = $step;
        }

        foreach ($screens as $screen) {
            if (isset($this->steps[$screen->key()]) || isset($this->screens[$screen->key()]) || $screen->key() === self::END) {
                throw new LogicException("The wizard step {$screen->key()} is registered twice.");
            }

            $this->screens[$screen->key()] = $screen;
        }
    }

    public static function wizard(?Step $end = null): self
    {
        return new self([new DealStep, new ObjectStep, new RoomsStep, new AreaStep, new BudgetStep, new OwnerStep, new TenantStep, new PetsStep], $end, [new EditScreenStep]);
    }

    /** An unnumbered screen by key (WP-55: `edit_screen`); null for a numbered step, the end step and an unknown key. */
    public function screen(string $key): ?Step
    {
        return $this->screens[$key] ?? null;
    }

    /** @return list<Step> */
    public function screens(): array
    {
        return array_values($this->screens);
    }

    /** @return list<Step> */
    public function steps(): array
    {
        return array_values($this->steps);
    }

    public function first(): Step
    {
        return $this->steps()[0] ?? throw new LogicException('The wizard has no step.');
    }

    /** A numbered step by key; null for the end step and an unknown key. */
    public function step(string $key): ?Step
    {
        return $this->steps[$key] ?? null;
    }

    public function end(): ?Step
    {
        return $this->end;
    }

    /** @return list<Step> */
    public function shown(WizardState $state): array
    {
        return array_values(array_filter($this->steps, static fn (Step $step): bool => $step->isShown($state)));
    }

    /**
     * N and M of the step in the state's branch; null before a deal is chosen, for a step the branch does not show and
     * for the end step.
     *
     * @return array{0: int, 1: int}|null
     */
    public function position(WizardState $state, string $key): ?array
    {
        if ($state->filters === null) {
            return null;
        }

        $keys = $this->shownKeys($state);
        $index = array_search($key, $keys, true);

        return $index === false ? null : [$index + 1, count($keys)];
    }

    /** The next shown step after this one, or `END` after the last one. */
    public function next(WizardState $state, string $key): string
    {
        $keys = $this->shownKeys($state);
        $index = array_search($key, $keys, true);

        return $index === false ? self::END : ($keys[$index + 1] ?? self::END);
    }

    /** The shown step before this one (before the end: the last shown step); null on the first. */
    public function previous(WizardState $state, string $key): ?string
    {
        $keys = $this->shownKeys($state);

        if ($key === self::END) {
            return $keys === [] ? null : $keys[array_key_last($keys)];
        }

        $index = array_search($key, $keys, true);

        return $index === false || $index === 0 ? null : $keys[$index - 1];
    }

    /** @return list<string> */
    private function shownKeys(WizardState $state): array
    {
        return array_map(static fn (Step $step): string => $step->key(), $this->shown($state));
    }
}
