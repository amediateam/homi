<?php

namespace App\Telegram\Conversations\RadarWizard;

use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;

/**
 * Step 2 — the object (BOT-038, TXT-BOT-013, BTN-009; BR-BOT-021): `s2:<ap, ho, ah, rm, cm or ld>` in the legacy layout
 * of the deal — long rent `Квартира · Дом / Квартира или дом · Комната / подселение / Помещение`, daily rent
 * `Квартира · Дом / Комната / подселение`, sale `Квартира · Дом / Квартира или дом · Участок / Помещение`. Nothing is
 * ticked until the user answers. An object the deal does not offer (a forged press) is outdated. The rooms are reset
 * when the new object has no rooms step.
 */
final class ObjectStep implements Step
{
    /** Each option's types. */
    public const array OBJECTS = [
        'ap' => ['apartment'], 'ho' => ['house'], 'ah' => ['apartment', 'house'], 'rm' => ['room'], 'cm' => ['commercial'], 'ld' => ['land'],
    ];

    /** The options' labels. */
    private const array LABELS = ['ap' => 'flat', 'ho' => 'house', 'ah' => 'flat_or_house', 'rm' => 'room', 'cm' => 'commercial', 'ld' => 'land'];

    /** The legacy rows of each deal. */
    private const array LAYOUT = [
        'rent_long' => [['ap', 'ho'], ['ah', 'rm'], ['cm']],
        'rent_daily' => [['ap', 'ho'], ['rm']],
        'sale' => [['ap', 'ho'], ['ah', 'ld'], ['cm']],
    ];

    /**
     * Whether the deal offers an option with exactly these types (a deal edited from the review keeps such an object).
     *
     * @param  list<string>  $types
     */
    public static function allows(string $deal, array $types): bool
    {
        foreach (array_merge(...self::LAYOUT[$deal] ?? [[]]) as $code) {
            if (self::OBJECTS[$code] === $types) {
                return true;
            }
        }

        return false;
    }

    public function key(): string
    {
        return 'object';
    }

    public function ops(): array
    {
        return ['s2'];
    }

    public function isShown(WizardState $state): bool
    {
        return true;
    }

    public function render(WizardState $state, WizardRun $run): StepView
    {
        $filters = $state->filters();
        $chosen = $state->isAnswered('object') ? array_map(static fn ($type): string => $type->value, $filters->types) : null;
        $keyboard = InlineKeyboard::make();

        foreach (self::LAYOUT[$filters->deal->value] as $row) {
            $keyboard->row();

            foreach ($row as $code) {
                $keyboard->callback(BotText::plain('wizard.object.'.self::LABELS[$code], [], $run->locale), $run->data('s2', $code))->selected(self::OBJECTS[$code] === $chosen);
            }
        }

        return new StepView([BotText::get('wizard.object.question', [], $run->locale)], $keyboard);
    }

    public function handle(string $op, ?string $value, WizardState $state, WizardRun $run): Transition
    {
        $offered = array_merge(...self::LAYOUT[$state->filters()->deal->value]);

        if ($op !== 's2' || $value === null || ! in_array($value, $offered, true)) {
            return Transition::stale();
        }

        $run->change($state, static fn (array $filters): array => [...$filters, 'types' => self::OBJECTS[$value]]);
        $state->answer('object');

        return Transition::next();
    }
}
