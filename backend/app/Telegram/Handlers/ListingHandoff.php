<?php

namespace App\Telegram\Handlers;

use App\Exceptions\Sources\SourceNotFound;
use App\Exceptions\Sources\SourceUnavailable;
use App\Models\User;
use App\Services\Sources\Data\SourceRef;
use App\Services\Sources\SourceContext;
use App\Services\Sources\SourceManager;
use App\Telegram\DeepLinks\MiniAppUrl;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\ListingTitleLine;
use App\Telegram\Replies\SendMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The third message of `/start` with a listing number (WP-52, section 3; BOT-031, BTN-004): the preview through
 * `source.listings.card` with the user's locale and currency (a preview records no view; hidden lists and blocked
 * authors do not apply — the user asked for this listing). Found and active (`statusText` null) → `handoff.body` with
 * the escaped `ListingTitleLine` and `🏠 Открыть квартиру` (`web_app`, primary) to the number of the answer (a
 * listing merged at the source answers another number). Not found or withdrawn → nothing. Unavailable →
 * `common.source_unavailable` with the button for the number asked, logged once a minute. Not a listing card: no demo
 * marker, no delivered-card row.
 */
final readonly class ListingHandoff
{
    public function __construct(private SourceManager $sources) {}

    /** @return array{message: ?SendMessage, source: ?SourceRef} */
    public function for(User $user, string $locale, int $number): array
    {
        $context = new SourceContext($locale, $user->settings?->currency->value ?? 'USD', $user);

        try {
            $preview = $this->sources->listings('source.listings.card', $context)->source->preview($number, $context);
        } catch (SourceNotFound) {
            return ['message' => null, 'source' => null];
        } catch (SourceUnavailable) {
            if (Cache::add('bot:handoff:unavailable_logged', true, 60)) {
                Log::warning('bot.handoff.source_unavailable');
            }

            return ['message' => new SendMessage(BotText::get('common.source_unavailable', [], $locale), $this->button($locale, $number)), 'source' => null];
        }

        if ($preview->statusText !== null) {
            return ['message' => null, 'source' => null];
        }

        return [
            'message' => new SendMessage(BotText::get('handoff.body', ['title' => ListingTitleLine::for($preview)], $locale), $this->button($locale, $preview->number)),
            'source' => $preview->sourceRef,
        ];
    }

    private function button(string $locale, int $number): ?InlineKeyboard
    {
        $url = MiniAppUrl::listing($number);

        return $url === null ? null : InlineKeyboard::make()->webApp(BotText::plain('buttons.open_flat', [], $locale), $url)->primary();
    }
}
