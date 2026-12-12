<?php

namespace App\Telegram\Rendering;

use App\Enums\Currency;
use App\Services\Identity\SettingsOptions;
use App\Services\Identity\UserSettingsData;
use App\Services\Telegram\LanguageSwitcher;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Keyboards\InlineKeyboard;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\HtmlString;

/**
 * The `/settings` panel (WP-56, TXT-BOT-074, BTN-067 … BTN-072): one message with a bold heading, a paragraph per
 * setting with its current value and an italic last line (times are Asia/Tashkent), and the keyboard of the five rows.
 *
 * - The option buttons come from the option lists of the settings contract (`SettingsOptions`, the source of
 *   `options` in `GET /api/v1/settings`, BR-BOT-103): quiet hours by their index (`k1:st:q:<i>`, 3 to a row), digest
 *   hours by their index (`k1:st:d:<i>`, 2 to a row), the currency by its code (`k1:st:c:<USD or UZS>`), service news
 *   as `k1:st:n:<1 or 0>`, the language through WP-52's switch with origin `s` (`k1:lg:<ru, uz or en>:s`).
 * - The current value of each row carries `✅ ` (BR-BOT-003); a stored value that is not one of the options is shown as
 *   text in the panel and no option of its row is ticked.
 * - Legacy keeps a header button above each row that does nothing (`k1:nop`, LB-BOT-026). With `bot.dev035` on
 *   (DEV-035) the keyboard has the option rows only; the text already names each setting.
 * - The language row shows and ticks the language the panel is rendered in.
 *
 * In the text a digest of two times is `09:00, 19:00` (legacy's panel line); on its button `09:00 и 19:00`.
 */
final readonly class SettingsPanelRenderer
{
    /** The quiet-hour options per keyboard row, as legacy lays them out. */
    private const int QUIET_PER_ROW = 3;

    /** The digest options per keyboard row, as legacy lays them out. */
    private const int DIGEST_PER_ROW = 2;

    public function __construct(private SettingsOptions $options) {}

    public function render(UserSettingsData $settings, string $locale): PanelMessage
    {
        return new PanelMessage($this->text($settings, $locale), $this->keyboard($settings, $locale));
    }

    private function text(UserSettingsData $settings, string $locale): HtmlString
    {
        $quiet = $settings->quietHours->isOff()
            ? BotText::get('settings.panel.quiet_off', [], $locale)
            : Html::escape(self::window((int) $settings->quietHours->from, (int) $settings->quietHours->to));

        $paragraphs = [
            Html::bold(Html::raw(BotText::get('settings.panel.title', [], $locale)))->toHtml(),
            BotText::get('settings.panel.quiet', ['value' => Html::raw($quiet)], $locale),
            BotText::get('settings.panel.digest', ['value' => implode(', ', array_map(self::hour(...), $settings->digestHours->hours))], $locale),
            BotText::get('settings.panel.language', ['value' => Html::raw(BotText::get('buttons.lang_'.$locale, [], $locale))], $locale),
            BotText::get('settings.panel.currency', ['value' => Html::raw(BotText::get(self::currencyKey($settings->currency), [], $locale))], $locale),
            BotText::get('settings.panel.news', ['value' => Html::raw(BotText::get($settings->serviceNews ? 'settings.news.on' : 'settings.news.off', [], $locale))], $locale),
            Html::italic(Html::raw(BotText::get('settings.panel.timezone', [], $locale)))->toHtml(),
        ];

        return Html::raw(implode("\n\n", $paragraphs));
    }

    private function keyboard(UserSettingsData $settings, string $locale): InlineKeyboard
    {
        $keyboard = InlineKeyboard::make();
        $headers = Config::get('bot.dev035') !== true;

        $this->header($keyboard, $headers, 'quiet', $locale);
        $keyboard->maxPerRow(self::QUIET_PER_ROW);

        foreach ($this->options->quietHours() as $index => $option) {
            $label = $option === null ? BotText::plain('settings.quiet.off', [], $locale) : self::window($option['from'], $option['to']);
            $keyboard->callback($label, CallbackCodec::encode('st', 'q', (string) $index))
                ->selected($option === $settings->quietHours->toArray());
        }

        $keyboard->row();
        $this->header($keyboard, $headers, 'digest', $locale);
        $keyboard->maxPerRow(self::DIGEST_PER_ROW);

        foreach ($this->options->digestHours() as $index => $option) {
            $keyboard->callback(self::digestLabel($option, $locale), CallbackCodec::encode('st', 'd', (string) $index))
                ->selected($option === $settings->digestHours->hours);
        }

        $keyboard->row();
        $this->header($keyboard, $headers, 'language', $locale);
        $keyboard->maxPerRow(count(LanguageSwitcher::LOCALES));

        foreach (LanguageSwitcher::LOCALES as $code) {
            $keyboard->callback(BotText::plain('buttons.lang_'.$code, [], $locale), CallbackCodec::encode('lg', $code, 's'))
                ->selected($code === $locale);
        }

        $keyboard->row();
        $this->header($keyboard, $headers, 'currency', $locale);
        $keyboard->maxPerRow(count(Currency::cases()));

        foreach (Currency::cases() as $currency) {
            $keyboard->callback(BotText::plain(self::currencyKey($currency), [], $locale), CallbackCodec::encode('st', 'c', $currency->value))
                ->selected($currency === $settings->currency);
        }

        $keyboard->row();
        $this->header($keyboard, $headers, 'news', $locale);
        $keyboard->maxPerRow(2);

        foreach ([true, false] as $on) {
            $keyboard->callback(BotText::plain($on ? 'settings.news.on' : 'settings.news.off', [], $locale), CallbackCodec::encode('st', 'n', $on ? '1' : '0'))
                ->selected($on === $settings->serviceNews);
        }

        return $keyboard->row();
    }

    /** The header button of a row (BTN-067, `k1:nop`) on a row of its own, unless DEV-035 is on. */
    private function header(InlineKeyboard $keyboard, bool $headers, string $row, string $locale): void
    {
        if ($headers) {
            $keyboard->maxPerRow(1)->callback(BotText::plain('settings.headers.'.$row, [], $locale), CallbackCodec::encode('nop'))->row();
        }
    }

    /** @param  list<int>  $hours */
    private static function digestLabel(array $hours, string $locale): string
    {
        $times = array_map(self::hour(...), $hours);

        return count($times) === 2
            ? BotText::plain('settings.digest.and', ['first' => $times[0], 'second' => $times[1]], $locale)
            : implode(', ', $times);
    }

    private static function currencyKey(Currency $currency): string
    {
        return 'settings.currency.'.strtolower($currency->value);
    }

    private static function window(int $from, int $to): string
    {
        return self::hour($from).'–'.self::hour($to);
    }

    private static function hour(int $hour): string
    {
        return sprintf('%02d:00', $hour);
    }
}
