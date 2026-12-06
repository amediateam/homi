<?php

namespace App\Telegram\Conversations\RadarWizard;

use App\Enums\Deal;
use App\Enums\PropertyType;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;

/**
 * Step 3 — the rooms (BOT-039, TXT-BOT-014, BTN-010), shown for flats, houses or both (BR-BOT-022): `s3:<1, 2, 3, 4p,
 * 12, 23 or any>` laid out `1 · 2 · 3 · 4+ / 1–2 · 2–3 · Не важно`, `Не важно` ticked by default (BR-BOT-023); «4 or
 * more» is `rooms_min` 4 without a maximum. With `bot.dev046` on (DEV-046, off; tests `todo`) a sale of flats gets the
 * extra row `🏗 Только новостройки` (`nb`), which toggles `market = new` and stays on the step.
 */
final class RoomsStep implements Step
{
    /** Each option's `rooms_min` and `rooms_max`. */
    public const array ROOMS = ['1' => [1, 1], '2' => [2, 2], '3' => [3, 3], '4p' => [4, null], '12' => [1, 2], '23' => [2, 3], 'any' => [null, null]];

    private const array LABELS = ['1' => '1', '2' => '2', '3' => '3', '4p' => '4+', '12' => '1–2', '23' => '2–3'];

    public function key(): string
    {
        return 'rooms';
    }

    public function ops(): array
    {
        return ['s3', 'nb'];
    }

    public function isShown(WizardState $state): bool
    {
        $types = $state->filters->types ?? [PropertyType::Apartment];

        return $types !== [] && array_diff(array_map(static fn (PropertyType $type): string => $type->value, $types), ['apartment', 'house']) === [];
    }

    public function render(WizardState $state, WizardRun $run): StepView
    {
        $filters = $state->filters();
        $current = [$filters->roomsMin, $filters->roomsMax];
        $keyboard = InlineKeyboard::make();

        foreach ([['1', '2', '3', '4p'], ['12', '23', 'any']] as $row) {
            $keyboard->row();

            foreach ($row as $code) {
                $label = $code === 'any' ? BotText::plain('wizard.rooms.any', [], $run->locale) : self::LABELS[$code];
                $keyboard->callback($label, $run->data('s3', $code))->selected(self::ROOMS[$code] === $current);
            }
        }

        if ($this->newBuildsOffered($state, $run)) {
            $keyboard->row()->callback(BotText::plain('wizard.object.new_builds', [], $run->locale), $run->data('nb'))->selected($filters->market?->value === 'new');
        }

        return new StepView([BotText::get('wizard.rooms.question', [], $run->locale)], $keyboard);
    }

    public function handle(string $op, ?string $value, WizardState $state, WizardRun $run): Transition
    {
        if ($op === 'nb' && $value === null && $this->newBuildsOffered($state, $run)) {
            $run->change($state, static fn (array $filters): array => [...$filters, 'market' => $filters['market'] === 'new' ? null : 'new']);

            return Transition::stay();
        }

        if ($op !== 's3' || $value === null || ! isset(self::ROOMS[$value])) {
            return Transition::stale();
        }

        [$min, $max] = self::ROOMS[$value];
        $run->change($state, static fn (array $filters): array => [...$filters, 'rooms_min' => $min, 'rooms_max' => $max]);
        $state->answer('rooms');

        return Transition::next();
    }

    private function newBuildsOffered(WizardState $state, WizardRun $run): bool
    {
        return $run->flag('dev046') && $state->filters?->deal === Deal::Sale && $state->filters->types === [PropertyType::Apartment];
    }
}
