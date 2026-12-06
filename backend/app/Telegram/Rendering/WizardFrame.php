<?php

namespace App\Telegram\Rendering;

use App\Enums\PropertyType;
use App\Services\Search\SearchFilters;
use Illuminate\Support\HtmlString;

/**
 * The text of a radar wizard message (WP-54, TXT-BOT-010, TXT-BOT-011, BR-BOT-018): the header — `📡 Новый радар ·
 * шаг 1` before a deal is chosen, then `📡 Новый радар · шаг N из M`, in an edit of a saved radar `Изменение радара ·
 * шаг N из M` (fix of LB-BOT-015 and LB-BOT-016) — the context line `🏠 <сделка> · <объект или «любой объект»>[ ·
 * <комнаты>]`, then the step's paragraphs (question, hints) and a one-off note. Catalogue lines arrive escaped from
 * `BotText::get()`; this class only joins them into trusted HTML.
 */
final class WizardFrame
{
    /** The wizard's object label of each property type (`wizard.context.object.*`). */
    private const array OBJECTS = ['apartment' => 'flat', 'house' => 'house', 'room' => 'room', 'commercial' => 'commercial', 'land' => 'land'];

    /**
     * @param  array{0: int, 1: int}|null  $position  N and M; null before a deal is chosen
     * @param  list<string>  $lines  the step's paragraphs, catalogue HTML
     */
    public static function message(?array $position, bool $editRadar, ?string $context, array $lines, string $locale): HtmlString
    {
        $header = match (true) {
            $position === null => BotText::get('wizard.frame.step_first', [], $locale),
            $editRadar => BotText::get('radar.edit_step', ['n' => (string) $position[0], 'm' => (string) $position[1]], $locale),
            default => BotText::get('wizard.frame.step', ['n' => (string) $position[0], 'm' => (string) $position[1]], $locale),
        };
        $head = $context === null ? $header : $header."\n".$context;

        return Html::raw(implode("\n\n", [$head, ...$lines]));
    }

    /** @param  list<string>  $lines  catalogue HTML, one paragraph each */
    public static function paragraphs(array $lines): HtmlString
    {
        return Html::raw(implode("\n\n", $lines));
    }

    /** @param  array<string, string>  $params */
    public static function text(string $key, string $locale, array $params = []): HtmlString
    {
        return Html::raw(BotText::get($key, $params, $locale));
    }

    /** The context line (BR-BOT-018); the object reads «любой объект» until the object step is answered. */
    public static function context(SearchFilters $filters, bool $objectChosen, string $locale): string
    {
        $deal = BotText::get('wizard.context.deal.'.$filters->deal->value, [], $locale);
        $object = $objectChosen ? self::objects($filters->types, $locale) : BotText::get('wizard.context.any_object', [], $locale);
        $rooms = self::rooms($filters->roomsMin, $filters->roomsMax);

        return $rooms === null
            ? BotText::get('wizard.context.line', ['deal' => Html::raw($deal), 'object' => Html::raw($object)], $locale)
            : BotText::get('wizard.context.line_rooms', ['deal' => Html::raw($deal), 'object' => Html::raw($object), 'rooms' => Html::raw(BotText::get('wizard.context.rooms', ['rooms' => $rooms], $locale))], $locale);
    }

    /**
     * The object labels of the types, joined (`квартира, дом`).
     *
     * @param  list<PropertyType>  $types
     */
    public static function objects(array $types, string $locale): string
    {
        return implode(', ', array_map(static fn (PropertyType $type): string => BotText::get('wizard.context.object.'.self::OBJECTS[$type->value], [], $locale), $types));
    }

    /** `2`, `2–3`, `4+`, or null for any number of rooms. */
    public static function rooms(?int $min, ?int $max): ?string
    {
        return match (true) {
            $min !== null && $max !== null => $min === $max ? (string) $min : $min.'–'.$max,
            $min !== null => $min.'+',
            $max !== null => '1–'.$max,
            default => null,
        };
    }
}
