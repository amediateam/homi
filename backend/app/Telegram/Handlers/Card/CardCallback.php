<?php

namespace App\Telegram\Handlers\Card;

use App\Enums\ContactRequestStatus;
use App\Enums\Delivery\CardMessageState;
use App\Enums\Delivery\CardOrigin;
use App\Enums\NoticeKind;
use App\Models\BotListingMessage;
use App\Models\BotNotice;
use App\Models\ContactRequest;
use App\Services\Delivery\CardSender;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Handlers\OpenListingByNumber;
use App\Telegram\Handlers\StaleCallbackHandler;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\ListingCardData;
use App\Telegram\Rendering\ListingCardDataFactory;
use App\Telegram\Replies\EditKeyboard;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;

/**
 * The buttons under a card (WP-53, "Callback handlers"): data `k1:cd:<number in base 36>:<operation>[:<argument>]`.
 *
 * | Operation | Argument | Runs |
 * | --------- | -------- | ---- |
 * | `map`, `ph` | none | `ShowOnMap`, `ShowPhotos` |
 * | `ct` | optional request ULID on a given notice | `ShowContact` |
 * | `fv`, `rt` | `1` or `0`, the state the button sets | `ToggleFavourite`, `MarkRented` |
 * | `ag` | `1`; `0` only while `bot.dev010` is on | `VoteRealtor` |
 * | `hs`, `hx` | none | `HideSimilar` (submenu, cancel) |
 * | `hc`, `hd`, `ha` | none, or a radar key (an upper-case ULID) | `HideSimilar` (a rule) |
 *
 * Any other operation or argument goes to the stale-button handler, so a forged press runs nothing. The channel, the
 * district and the author are never read from the data (SEC-REQ-011).
 *
 * The card is loaded once, for the actor and in their locale, from the current server state: every copy of a card
 * keeps working and acts on today's listing, and only the pressed copy changes (BR-BOT-010, BOT-024). Common answers
 * come before any operation: an unknown number → the outdated alert, the keyboard left as it is; a source that is down
 * → `common.source_unavailable` (logged once a minute), nothing changed; a withdrawn listing → the pressed copy
 * re-rendered into the `Withdrawn` variant and a silent answer — except `fv`, which still sets the favourite
 * (section 11).
 *
 * A press that redraws the message as the full card (`fv`, `rt`, `ag` under `bot.dev010`, any press on a withdrawn
 * listing) needs `CardCopyGate`: a copy the delivered-card log does not hold is a card open of DEC-126, refused past
 * the daily cap with the toast `card.daily_limit` — no redraw, no write (security review F1). While `bot.card.actions`
 * is off, the operations of rows 3 and 4 are outdated buttons.
 */
final readonly class CardCallback implements CallbackHandler
{
    /** @var array<string, class-string<CardOperation>> */
    private const array OPERATIONS = [
        'map' => ShowOnMap::class, 'ph' => ShowPhotos::class, 'ct' => ShowContact::class,
        'fv' => ToggleFavourite::class, 'rt' => MarkRented::class, 'ag' => VoteRealtor::class,
        'hs' => HideSimilar::class, 'hx' => HideSimilar::class, 'hc' => HideSimilar::class, 'hd' => HideSimilar::class, 'ha' => HideSimilar::class,
    ];

    /** The operations of rows 3 and 4, which `bot.card.actions` switches off (a production kill switch). */
    private const array ACTIONS = ['fv', 'rt', 'ag', 'hs', 'hx', 'hc', 'hd', 'ha'];

    /** A radar key: an upper-case ULID (`Radar::newUniqueId()`). */
    private const string RADAR_KEY = '/^[0-9A-HJKMNP-TV-Z]{26}$/D';

    public function __construct(private ListingCardDataFactory $cards, private CardSender $sender, private CardCopyGate $copies) {}

    public function accepts(BotContext $ctx, CallbackPayload $payload): bool
    {
        $number = CallbackCodec::fromBase36($payload->args[0] ?? '');

        return $payload->action === 'cd' && $number !== null && $number > 0
            && isset($payload->args[1], self::OPERATIONS[$payload->args[1]]) && self::validArgument($payload->args[1], array_slice($payload->args, 2))
            && (Config::boolean('bot.card.actions', true) || ! in_array($payload->args[1], self::ACTIONS, true));
    }

    /**
     * Whether the operation redraws the pressed message as the full card (`CardSender::rerender()`): a withdrawn
     * listing, a favourite or rented press, a realtor press under DEV-010, and a map press on a listing that lost its
     * point (`ShowOnMap` redraws the copy without the button).
     */
    private static function redraws(string $op, ListingCardData $card): bool
    {
        return $card->withdrawn || $op === 'fv' || $op === 'rt' || ($op === 'ag' && Config::boolean('bot.dev010', false))
            || ($op === 'map' && ! $card->hasPoint());
    }

    /** @param  list<string>  $rest  the arguments after the operation */
    private static function validArgument(string $op, array $rest): bool
    {
        $value = $rest[0] ?? null;

        return count($rest) <= 1 && match ($op) {
            'fv', 'rt' => $value === '1' || $value === '0',
            'ag' => $value === '1' || ($value === '0' && Config::boolean('bot.dev010', false)),
            'hc', 'hd', 'ha' => $value === null || preg_match(self::RADAR_KEY, $value) === 1,
            'ct' => $value === null || Str::isUlid($value),
            default => $value === null,
        };
    }

    public function handle(BotContext $ctx, CallbackPayload $payload): array
    {
        $number = (int) CallbackCodec::fromBase36($payload->args[0]);
        $op = $payload->args[1];
        $requestId = $op === 'ct' ? ($payload->args[2] ?? null) : null;

        if ($requestId === null && $ctx->messageId !== null && BotListingMessage::query()
            ->where('user_id', $ctx->user->id)
            ->where('chat_id', $ctx->chatId)
            ->where('message_id', $ctx->messageId)
            ->where('listing_number', $number)
            ->whereIn('origin', CardOrigin::cards())
            ->whereIn('state', [CardMessageState::EditFailed, CardMessageState::EditedWithdrawn, CardMessageState::EditedTakedown])
            ->exists()) {
            return [new Toast(BotText::plain('card.withdrawn_toast', [], $ctx->locale)), new EditKeyboard(null)];
        }

        $lookup = $this->cards->for($ctx->user, $number, $ctx->locale);

        if ($lookup->isNotFound()) {
            return StaleCallbackHandler::replies($ctx->locale, removeKeyboard: false);
        }

        if (! $lookup->isFound()) {
            return [OpenListingByNumber::unavailable($ctx->locale)];
        }

        $card = $lookup->card;
        if ($op === 'ct') {
            $noticeStatus = $requestId === null
                ? $this->legacyRequestNoticeStatus($ctx, $number)
                : ContactRequest::query()->whereKey($requestId)->where('seeker_id', $ctx->user->id)->where('listing_number', $number)->first(['status'])?->status;

            if ($requestId !== null || $noticeStatus !== null) {
                return $noticeStatus === ContactRequestStatus::Given
                    ? app(ShowContact::class)->disclose($ctx, $card, removeKeyboard: false)
                    : StaleCallbackHandler::replies($ctx->locale, removeKeyboard: false);
            }
        }

        if (self::redraws($op, $card) && ! $this->copies->allows($ctx, $card->number, $number)) {
            return [new Toast(BotText::plain('card.daily_limit', [], $ctx->locale))];
        }

        if ($card->withdrawn && $op !== 'fv') {
            $this->sender->rerender($ctx, $card);

            return [new SilentAnswer];
        }

        return app(self::OPERATIONS[$op])->run($ctx, $card, $op, $payload->args[2] ?? null);
    }

    private function legacyRequestNoticeStatus(BotContext $ctx, int $number): ?ContactRequestStatus
    {
        if ($ctx->messageId === null) {
            return null;
        }

        $status = BotNotice::query()->where('kind', NoticeKind::RequestGiven)->where('bot_notices.status', 'sent')
            ->where('user_id', $ctx->user->id)->where('chat_id', $ctx->chatId)->where('message_id', $ctx->messageId)
            ->join('contact_requests', 'contact_requests.id', '=', 'bot_notices.subject')
            ->where('contact_requests.seeker_id', $ctx->user->id)->where('contact_requests.listing_number', $number)
            ->value('contact_requests.status');

        return is_string($status) ? ContactRequestStatus::tryFrom($status) : null;
    }
}
