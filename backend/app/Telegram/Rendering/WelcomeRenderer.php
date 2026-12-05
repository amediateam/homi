<?php

namespace App\Telegram\Rendering;

use App\Enums\SourceDriver;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\User;
use App\Services\Sources\Data\CityData;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use App\Services\Telegram\DemoDataState;
use App\Services\Telegram\WelcomeCounters;
use App\Telegram\DeepLinks\MiniAppUrl;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Replies\EditMessage;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Updates\HandlerRegistry;
use Illuminate\Support\HtmlString;

/**
 * The welcome of `/start` (WP-52, section 1; TXT-BOT-006, TXT-BOT-007): `welcome.intro` with the cities of the
 * reference in the user's language (each through `CityNames`; the catalogue's names alone while the reference is
 * unavailable), the counters line (`welcome.counters`, the active count bold, both through `BotFormat::number()`;
 * left out while `WelcomeCounters` has no value), the bold heading and `welcome.body` — in the order of the legacy
 * text — and `welcome.demo_notice` as the last paragraph while the user sees stub data (`DemoDataState`, or counters
 * answered by the stub). No personal data.
 *
 * Its keyboard (BTN-001 … BTN-003): `📱 Открыть <brand>` (`web_app` to `MiniAppUrl::home()`, primary; left out while the
 * address is unset), `📡 Включить радар` (`k1:nw`), and the two languages other than the current one in the fixed order
 * ru, uz, en (`k1:lg:<code>`) — that row only while the action `lg` has a handler, so the buttons are never outdated.
 */
final readonly class WelcomeRenderer
{
    private const array LANGUAGES = ['ru', 'uz', 'en'];

    public function __construct(
        private WelcomeCounters $counters,
        private DemoDataState $demo,
        private SourceManager $sources,
        private HandlerRegistry $registry,
    ) {}

    public function message(User $user, string $locale): SendMessage
    {
        return new SendMessage($this->text($user, $locale), $this->keyboard($locale));
    }

    /** The same welcome as an edit of the pressed message (a language button, WP-52 section 4). */
    public function edit(User $user, string $locale): EditMessage
    {
        return new EditMessage($this->text($user, $locale), $this->keyboard($locale));
    }

    private function text(User $user, string $locale): HtmlString
    {
        $counts = $this->counters->get();
        $lines = [BotText::get('welcome.intro', ['cities' => implode(', ', $this->cities($locale))], $locale)];

        if ($counts !== null) {
            $lines[] = BotText::get('welcome.counters', [
                'active' => Html::bold(BotFormat::number($counts->active, $locale)),
                'new' => BotFormat::number($counts->new, $locale),
            ], $locale);
        }

        $text = implode("\n", $lines)."\n\n".Html::bold(BotText::get('welcome.heading', [], $locale))->toHtml()."\n".BotText::get('welcome.body', [], $locale);

        if ($counts?->driver === SourceDriver::Stub || $this->demo->listingsOnStub($user)) {
            $text .= "\n\n".BotText::get('welcome.demo_notice', [], $locale);
        }

        return new HtmlString($text);
    }

    /** @return list<string> */
    private function cities(string $locale): array
    {
        $context = SourceContext::system($locale);

        try {
            $cities = $this->sources->reference('source.reference', $context)->source->reference($context)->cities;
        } catch (SourceUnavailable) {
            return CityNames::catalogue($locale);
        }

        return array_map(fn (CityData $city): string => CityNames::name($city->code, $city->name, $locale), $cities);
    }

    private function keyboard(string $locale): InlineKeyboard
    {
        $keyboard = InlineKeyboard::make();
        $home = MiniAppUrl::home();

        if ($home !== null) {
            $keyboard->webApp(BotText::plain('buttons.open_app', [], $locale), $home)->primary()->row();
        }

        $keyboard->callback(BotText::plain('buttons.radar_on', [], $locale), 'k1:nw')->row();

        if ($this->registry->callbackFor('lg') !== null) {
            foreach (array_diff(self::LANGUAGES, [$locale]) as $code) {
                $keyboard->callback(BotText::plain('buttons.lang_'.$code, [], $locale), 'k1:lg:'.$code);
            }
        }

        return $keyboard;
    }
}
