<?php

namespace App\Telegram\Handlers\Card;

use App\Enums\Delivery\CardOrigin;
use App\Exceptions\Listings\ContactUnavailable;
use App\Exceptions\Sources\SourceNotFound;
use App\Exceptions\Sources\SourceUnavailable;
use App\Services\Delivery\CardSender;
use App\Services\Listings\ContactService;
use App\Services\Sources\Data\ListingContact;
use App\Services\Sources\SourceContext;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Handlers\OpenListingByNumber;
use App\Telegram\Handlers\StaleCallbackHandler;
use App\Telegram\Keyboards\InlineKeyboard;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\ListingCardData;
use App\Telegram\Replies\Reply;
use App\Telegram\Replies\SendMessage;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `📞 Показать номер` (WP-53, section 12; DEC-52): `ContactService::disclose(…, 'bot')` — the quota and the event of
 * WP-43 — then a silent answer and one reply to the card: `card.phone` with the display number, or, when the source
 * has only a link (Q-API-062), `card.call_link` with one `url` button to it (`InlineKeyboard::callLink()`; a link on any
 * other host answers `card.phone_unavailable` instead). `ContactUnavailable` (no number, or the quota) answers that
 * toast and sends nothing; a listing without a number (an outdated or forged button) goes to the stale-button handler.
 *
 * The number travels in that one reply only: it is not logged and not kept. The reply's message id (ids only) is written
 * to `bot_listing_messages` with origin `phone` (WP-57, G1) — the number reply and the call-link reply alike — so a
 * takedown can replace it.
 * A ledger row discloses at most once: the row is claimed before `disclose()` and its outcome kept (its name only); a
 * retry of the update repeats a refusal, and after a disclosure answers silently without a number — the user presses
 * again for it.
 */
final readonly class ShowContact implements CardOperation
{
    /** How long the outcome of a ledger row is kept: longer than every retry of the job. */
    private const int ROW_SECONDS = 3600;

    public function __construct(private ContactService $contacts) {}

    public function run(BotContext $ctx, ListingCardData $card, string $op, ?string $value): array
    {
        return $this->disclose($ctx, $card);
    }

    /** @return list<Reply> */
    public function disclose(BotContext $ctx, ListingCardData $card, bool $removeKeyboard = true): array
    {
        if (! $card->hasPhone) {
            return StaleCallbackHandler::replies($ctx->locale, $removeKeyboard);
        }

        $claim = $ctx->ledgerRowId === null ? null : 'bot:contact:row:'.$ctx->ledgerRowId;

        if ($claim !== null && ! Cache::add($claim, 'claimed', self::ROW_SECONDS)) {
            $outcome = Cache::get($claim);

            return self::refusal($ctx->locale, is_string($outcome) ? $outcome : 'disclosed') ?? [new SilentAnswer];
        }

        try {
            $contact = $this->contacts->disclose($ctx->user, $card->number, new SourceContext($ctx->locale, $card->currency, $ctx->user), ContactService::BOT);
        } catch (ContactUnavailable|SourceNotFound|SourceUnavailable $refused) {
            $outcome = match (true) {
                $refused instanceof SourceNotFound => 'not_found',
                $refused instanceof SourceUnavailable => 'source_unavailable',
                default => 'unavailable',
            };
            self::keep($claim, $outcome);

            return self::refusal($ctx->locale, $outcome) ?? [new SilentAnswer];
        } catch (Throwable $failure) {
            if ($claim !== null) {
                Cache::forget($claim);
            }

            throw $failure;
        }

        self::keep($claim, 'disclosed');

        return self::reply($ctx, $card, $contact);
    }

    /** @return list<Reply> the answer and the reply with the number or the call link; the toast for a link on another host */
    private static function reply(BotContext $ctx, ListingCardData $card, ListingContact $contact): array
    {
        $logged = static function (int $messageId) use ($ctx, $card): void {
            CardSender::logCompanion($ctx->user, $ctx->chatId, $messageId, $card, CardOrigin::Phone);
            app(BotEvents::class)->add($ctx->user, 'bot_card_action', ['op' => 'phone']);
        };

        if ($contact->phoneDisplay !== null && trim($contact->phoneDisplay) !== '') {
            return [new SilentAnswer, (new SendMessage(BotText::get('card.phone', ['phone' => $contact->phoneDisplay], $ctx->locale), replyTo: $ctx->messageId))->whenSent($logged)];
        }

        if (! InlineKeyboard::callLinkAllowed($contact->callUrl)) {
            Log::warning('bot.card.call_link_refused', ['update_id' => $ctx->updateId, 'user_id' => $ctx->user->id]);

            return [new Toast(BotText::plain('card.phone_unavailable', [], $ctx->locale))];
        }

        $keyboard = InlineKeyboard::make()->callLink(BotText::plain('card.call_button', [], $ctx->locale), $contact->callUrl);

        return [new SilentAnswer, (new SendMessage(BotText::get('card.call_link', [], $ctx->locale), $keyboard, replyTo: $ctx->messageId))->whenSent($logged)];
    }

    /** @return list<Reply>|null the answer of a refused disclosure, null for a disclosure */
    private static function refusal(string $locale, string $outcome): ?array
    {
        return match ($outcome) {
            'not_found' => StaleCallbackHandler::replies($locale, removeKeyboard: false),
            'source_unavailable' => [OpenListingByNumber::unavailable($locale)],
            'unavailable' => [new Toast(BotText::plain('card.phone_unavailable', [], $locale))],
            default => null,
        };
    }

    private static function keep(?string $claim, string $outcome): void
    {
        if ($claim !== null) {
            Cache::put($claim, $outcome, self::ROW_SECONDS);
        }
    }
}
