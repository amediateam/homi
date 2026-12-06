<?php

namespace App\Telegram\Conversations\RadarWizard;

use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Sources\Data\CityData;
use App\Services\Sources\Data\NamedCode;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Keyboards\AreaKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\CityNames;

/**
 * Step 4 — the area (BOT-040; TXT-BOT-015 with the city's hint, TXT-BOT-016 or TXT-BOT-017; keyboard `AreaKeyboard`).
 * Legacy behaviour, `bot.dev026` off:
 *
 * - a district (`ds:<position>`) toggles in place and clears the zones (the normaliser keeps the zones and drops the
 *   districts when both are set, so a tick would otherwise do nothing); `<Город> целиком` (`wc`) clears districts and
 *   zones and stays; `Готово (N)` (`dn`) goes on, `N = 0` meaning the whole city (BR-BOT-028, BR-BOT-029);
 * - a city (`ct:<position>`) selects it with the whole city and jumps to the budget (LB-BOT-002);
 * - `🏛 Центр`, `🏙 Ближе к центру` (`zn:center`, `zn:near_center`) toggle the zone, clear the districts without a
 *   notice and jump (BR-BOT-030, LB-BOT-001, LB-BOT-031); `🚇 Рядом с метро` (`zn:metro`) toggles `near_metro`, keeps
 *   the districts and jumps.
 *
 * With `bot.dev026` on (DEV-026, off; tests `todo`) city, zone and metro presses stay on the step, and a zone that
 * cleared districts adds the line `wizard.area.zone_cleared_districts`. In an edit mode every jump returns to the step
 * the edit returns to (`Transition::next()`). A position outside the rendered list, a zone the city does not have and a
 * district that left the reference data are outdated.
 */
final class AreaStep implements Step
{
    public function key(): string
    {
        return 'area';
    }

    public function isShown(WizardState $state): bool
    {
        return true;
    }

    public function render(WizardState $state, WizardRun $run): StepView
    {
        $filters = $state->filters();
        $city = $this->city($filters->city, $run);
        $cities = $run->reference->cities();
        $districts = AreaKeyboard::sorted($city->districts, $run->locale);
        $state->cities = array_map(static fn (CityData $candidate): string => $candidate->code, $cities);
        $state->districts = array_map(static fn (NamedCode $district): string => $district->code, $districts);
        $keyboard = AreaKeyboard::for($cities, $city, $districts, $filters->districts, $filters->zones, $filters->nearMetro, $run->locale, $run->data(...));

        return new StepView([BotText::get('wizard.area.question', [], $run->locale), $this->hint($city, $run->locale)], $keyboard);
    }

    public function handle(string $op, ?string $value, WizardState $state, WizardRun $run): Transition
    {
        $filters = $state->filters();
        $city = $this->city($filters->city, $run);
        $inPlace = $run->flag('dev026');

        switch ($op) {
            case 'dn':
                if ($value !== null) {
                    return Transition::stale();
                }

                $state->answer('area');

                return Transition::next();

            case 'wc':
                if ($value !== null) {
                    return Transition::stale();
                }

                $run->change($state, static fn (array $draft): array => [...$draft, 'districts' => [], 'zones' => []]);

                return Transition::stay();

            case 'ds':
                $code = $this->resolve($value, $state->districts);

                if ($code === null) {
                    return Transition::stale();
                }

                $run->change($state, static fn (array $draft): array => [
                    ...$draft,
                    'districts' => in_array($code, $draft['districts'], true) ? array_values(array_diff($draft['districts'], [$code])) : [...$draft['districts'], $code],
                    'zones' => [],
                ]);

                return Transition::stay();

            case 'ct':
                $code = $this->resolve($value, $state->cities);
                $chosen = $code === null ? null : $run->reference->city($code);

                if ($chosen === null) {
                    return Transition::stale();
                }

                $run->change($state, static fn (array $draft): array => [
                    ...$draft, 'city' => $chosen->code, 'districts' => [], 'zones' => [], 'near_metro' => $chosen->hasMetro && $draft['near_metro'] === true,
                ]);
                $state->answer('area');

                return $inPlace ? Transition::stay() : Transition::next();

            case 'zn':
                if ($value === 'metro') {
                    if (! $city->hasMetro) {
                        return Transition::stale();
                    }

                    $run->change($state, static fn (array $draft): array => [...$draft, 'near_metro' => $draft['near_metro'] !== true]);
                } else {
                    if (! in_array($value, array_map(static fn (NamedCode $zone): string => $zone->code, $city->zones), true)) {
                        return Transition::stale();
                    }

                    $cleared = $filters->districts !== [];
                    $run->change($state, static fn (array $draft): array => [
                        ...$draft,
                        'zones' => in_array($value, $draft['zones'], true) ? array_values(array_diff($draft['zones'], [$value])) : [...$draft['zones'], $value],
                        'districts' => [],
                    ]);

                    if ($inPlace) {
                        return Transition::stay($cleared ? 'wizard.area.zone_cleared_districts' : null);
                    }
                }

                $state->answer('area');

                return $inPlace ? Transition::stay() : Transition::next();

            default:
                return Transition::stale();
        }
    }

    /** @throws SourceUnavailable when the draft's city left the reference data */
    private function city(string $code, WizardRun $run): CityData
    {
        return $run->reference->city($code) ?? throw new SourceUnavailable('The city of the draft is not in the reference data.');
    }

    /** @param  list<string>  $rendered */
    private function resolve(?string $position, array $rendered): ?string
    {
        $index = $position === null ? null : CallbackCodec::fromBase36($position);

        return $index === null ? null : ($rendered[$index] ?? null);
    }

    /** TXT-BOT-016 for a city with zones, TXT-BOT-017 (a) for the region, (c) for a city without districts, else (b). */
    private function hint(CityData $city, string $locale): string
    {
        return match (true) {
            $city->zones !== [] => BotText::get('wizard.area.hint_tashkent', [], $locale),
            $city->isRegion => BotText::get('wizard.area.hint_region', [], $locale),
            $city->districts === [] => BotText::get('wizard.area.hint_kokand', [], $locale),
            default => BotText::get('wizard.area.hint_city', ['city' => CityNames::name($city->code, $city->name, $locale)], $locale),
        };
    }
}
