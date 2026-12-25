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
 * - a city (`ct:<position>`) selects it with the whole city and jumps to the budget (LB-BOT-002); the current city is a
 *   silent no-op that keeps the districts;
 * - `🏛 Центр`, `🏙 Ближе к центру` (`zn:center`, `zn:near_center`) toggle the zone, clear the districts without a
 *   notice and jump (BR-BOT-030, LB-BOT-001, LB-BOT-031); `🚇 Рядом с метро` (`zn:metro`) toggles `near_metro`, keeps
 *   the districts and jumps.
 *
 * With `bot.dev026` on (DEV-026, off; tests `todo`) city, zone and metro presses stay on the step, and a zone that
 * cleared districts adds the line `wizard.area.zone_cleared_districts`. In an edit mode every jump returns to the step
 * the edit returns to (`Transition::next()`). A position resolves against the reference data read again, and only
 * while the fingerprint of the rendered cities and districts (`WizardState::$areaKey`) still matches: a reference that
 * changed since, a position outside the list, a zone the city does not have and a district that left the reference
 * data are outdated. No reference code is stored for a press, so none can make the conversation store refuse a write.
 */
final class AreaStep implements Step
{
    public function key(): string
    {
        return 'area';
    }

    public function ops(): array
    {
        return ['dn', 'wc', 'ds', 'ct', 'zn'];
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
        $state->areaKey = self::fingerprint($cities, $districts);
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
                $code = $this->resolve($value, $this->rendered($state, $city, $run)[1] ?? []);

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
                $code = $this->resolve($value, $this->rendered($state, $city, $run)[0] ?? []);
                $chosen = $code === null ? null : $run->reference->city($code);

                if ($chosen === null) {
                    return Transition::stale();
                }

                if ($chosen->code === $filters->city) {
                    return Transition::stay();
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

    /**
     * The city codes and the sorted district codes the rendered keyboard showed, read from the reference data again;
     * null when the reference changed since (the fingerprint differs), so a position may point elsewhere.
     *
     * @return array{0: list<string>, 1: list<string>}|null
     *
     * @throws SourceUnavailable
     */
    private function rendered(WizardState $state, CityData $city, WizardRun $run): ?array
    {
        $cities = $run->reference->cities();
        $districts = AreaKeyboard::sorted($city->districts, $run->locale);

        if ($state->areaKey === null || ! hash_equals($state->areaKey, self::fingerprint($cities, $districts))) {
            return null;
        }

        return [
            array_map(static fn (CityData $candidate): string => $candidate->code, $cities),
            array_map(static fn (NamedCode $district): string => $district->code, $districts),
        ];
    }

    /**
     * Twelve letters `a`–`p` from the SHA-256 of the cities and the districts in their rendered order: an id the
     * conversation store takes whatever the codes are (no digits, so never nine in a row).
     *
     * @param  list<CityData>  $cities
     * @param  list<NamedCode>  $districts
     */
    private static function fingerprint(array $cities, array $districts): string
    {
        $codes = [
            ...array_map(static fn (CityData $candidate): string => $candidate->code, $cities),
            "\x1E",
            ...array_map(static fn (NamedCode $district): string => $district->code, $districts),
        ];

        return strtr(substr(hash('sha256', implode("\x1F", $codes)), 0, 12), '0123456789abcdef', 'abcdefghijklmnop');
    }

    /** @param  list<string>  $rendered */
    private function resolve(?string $position, array $rendered): ?string
    {
        $index = $position === null ? null : CallbackCodec::fromBase36($position);

        return $index === null ? null : ($rendered[$index] ?? null);
    }

    /** TXT-BOT-016 for a city with zones, TXT-BOT-017 (a) for a region, (c) for a city without districts, else (b). */
    private function hint(CityData $city, string $locale): string
    {
        $name = ['city' => CityNames::name($city->code, $city->name, $locale)];

        return match (true) {
            $city->zones !== [] => BotText::get('wizard.area.hint_tashkent', [], $locale),
            $city->isRegion => BotText::get('wizard.area.hint_region', $name, $locale),
            $city->districts === [] => BotText::get('wizard.area.hint_kokand', $name, $locale),
            default => BotText::get('wizard.area.hint_city', $name, $locale),
        };
    }
}
