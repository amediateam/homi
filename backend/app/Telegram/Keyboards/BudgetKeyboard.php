<?php

namespace App\Telegram\Keyboards;

use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Rendering\BotFormat;
use App\Telegram\Rendering\BotText;
use Closure;

/**
 * The keyboard of the wizard's budget step (WP-54, step 5; BOT-041, BTN-018 … BTN-020): the presets `до $<amount>`
 * three per row (`s5:<amount in base 36>`; the amount in the locale's grouping, `$1 000` or `$1,000`), then `✍️ Своя
 * сумма` (`am`) · `Не важно` (`s5:any`), then `📊 Не дороже рынка` (`bm`) where it is offered. The current choice is
 * ticked: the preset equal to the maximum price, `Своя сумма` for a typed amount that is no preset, `Не важно` without
 * a maximum (the default); the toggle while it is on.
 */
final class BudgetKeyboard
{
    /**
     * @param  list<int>  $presets
     * @param  Closure(string, ?string): string  $data
     */
    public static function for(array $presets, ?int $priceMax, bool $belowMedianOffered, bool $belowMedian, string $locale, Closure $data): InlineKeyboard
    {
        $keyboard = InlineKeyboard::make()->maxPerRow(3);

        foreach ($presets as $amount) {
            $keyboard->callback(BotText::plain('wizard.budget.preset', ['price' => BotFormat::money($amount, $locale)], $locale), $data('s5', CallbackCodec::toBase36($amount)))->selected($amount === $priceMax);
        }

        $keyboard->row()
            ->callback(BotText::plain('wizard.budget.own_amount', [], $locale), $data('am', null))->selected($priceMax !== null && ! in_array($priceMax, $presets, true))
            ->callback(BotText::plain('wizard.budget.any', [], $locale), $data('s5', 'any'))->selected($priceMax === null);

        if ($belowMedianOffered) {
            $keyboard->row()->callback(BotText::plain('wizard.budget.below_market', [], $locale), $data('bm', null))->selected($belowMedian);
        }

        return $keyboard;
    }
}
