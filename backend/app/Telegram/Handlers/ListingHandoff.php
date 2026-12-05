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
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The third message of `/start` with a listing number (WP-52, section 3; BOT-031, BTN-004): the preview through
 * `source.listings.card` — the driver chosen for this user, the read made in the user's locale and currency but
 * without the user, so a legacy read is a background call that never waits for the outbound limiter and answers
 * `SourceUnavailable` beyond its share (a preview records no view and reads nothing personal; hidden lists and
 * blocked authors do not apply — the user asked for this listing). Found and active (`statusText` null) → `handoff.body` with
 * the escaped `ListingTitleLine` and `🏠 Открыть квартиру` (`web_app`, primary) to the number of the answer (a
 * listing merged at the source answers another number). Not found or withdrawn → nothing. Unavailable →
 * `common.source_unavailable` with the button for the number asked, logged once a minute. Not a listing card: no demo
 * marker, no delivered-card row.
 */
final readonly class ListingHandoff
{
    public function __construct(private SourceManager $sources) {}

    /**
     * Whether this user may have one more hand-off: at most `bot.limits.handoff_per_minute` a minute and
     * `bot.limits.handoff_per_day` a day (fixed windows keyed by the internal user id; each hand-off reads a listing
     * from the source). Decided once per ledger row, so a retry of the same update neither counts again nor loses
     * the hand-off it was allowed.
     */
    public function allows(User $user, ?int $ledgerRowId): bool
    {
        $memo = $ledgerRowId === null ? null : 'bot:handoff:row:'.$ledgerRowId;
        $known = $memo === null ? null : Cache::get($memo);

        if (is_bool($known)) {
            return $known;
        }

        $allowed = RateLimiter::hit('bot:handoff:minute:'.$user->id, 60) <= Config::integer('bot.limits.handoff_per_minute', 5)
            && RateLimiter::hit('bot:handoff:day:'.$user->id, 86_400) <= Config::integer('bot.limits.handoff_per_day', 50);

        if ($memo !== null) {
            Cache::put($memo, $allowed, 3600);
        }

        return $allowed;
    }

    /** @return array{message: ?SendMessage, source: ?SourceRef} */
    public function for(User $user, string $locale, int $number): array
    {
        $currency = $user->settings?->currency->value ?? 'USD';
        $read = new SourceContext($locale, $currency);

        try {
            $preview = $this->sources->listings('source.listings.card', new SourceContext($locale, $currency, $user))->source->preview($number, $read);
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
