<?php

namespace App\Telegram\Keyboards;

use App\Telegram\Rendering\BotText;
use Closure;

/**
 * The keyboard of the wizard's review (WP-54, BTN-025 … BTN-028): one relax button per row (`rx:<position>`, the
 * position in the offered codes the state keeps), the `✏️` buttons of the branch two per row (`ed:<step>`), `✅
 * Сохранить` (`sv`, style `primary`) and `✖️ Отмена` (`cx`), each on its own row.
 */
final class ReviewKeyboard
{
    /**
     * @param  list<string>  $relaxLabels  plain labels, in the order of the offered codes
     * @param  list<string>  $steps  the keys of the steps the branch shows, in order
     * @param  Closure(string, ?string): string  $data
     */
    public static function for(array $relaxLabels, array $steps, string $locale, Closure $data): InlineKeyboard
    {
        $keyboard = InlineKeyboard::make();

        foreach ($relaxLabels as $position => $label) {
            $keyboard->row()->callback($label, $data('rx', (string) $position));
        }

        $keyboard->row()->maxPerRow(2);

        foreach ($steps as $step) {
            $keyboard->callback(BotText::plain('review.edit.'.$step, [], $locale), $data('ed', $step));
        }

        return $keyboard->row()->maxPerRow(1)
            ->callback(BotText::plain('review.save', [], $locale), $data('sv', null))->primary()
            ->callback(BotText::plain('wizard.cancel', [], $locale), $data('cx', null));
    }
}
