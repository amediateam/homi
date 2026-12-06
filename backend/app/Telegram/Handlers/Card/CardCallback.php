<?php

namespace App\Telegram\Handlers\Card;

use App\Services\Delivery\CardSender;
use App\Telegram\Callbacks\CallbackCodec;
use App\Telegram\Callbacks\CallbackPayload;
use App\Telegram\Handlers\Contracts\CallbackHandler;
use App\Telegram\Handlers\OpenListingByNumber;
use App\Telegram\Handlers\StaleCallbackHandler;
use App\Telegram\Rendering\ListingCardDataFactory;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Updates\BotContext;

/**
 * The buttons under a card (WP-53, "Callback handlers"): data `k1:cd:<number in base 36>:<operation>`. Part A knows
 * the operations without an argument `map` (`ShowOnMap`), `ph` (`ShowPhotos`) and `ct` (`ShowContact`); any other
 * operation — those of part B (`fv`, `rt`, `ag`, `hs` and the submenu) included — or an argument goes to the
 * stale-button handler, so a forged press runs nothing.
 *
 * The card is loaded once, for the actor and in their locale, from the current server state (a copy pressed hours
 * later acts on today's listing, BR-BOT-010). Common answers come before any operation: an unknown number → the
 * outdated alert, the keyboard left as it is; a source that is down → `common.source_unavailable` (logged once a
 * minute); a withdrawn listing → the pressed copy re-rendered into the `Withdrawn` variant and a silent answer.
 */
final readonly class CardCallback implements CallbackHandler
{
    /** @var array<string, class-string<CardOperation>> */
    private const array OPERATIONS = ['map' => ShowOnMap::class, 'ph' => ShowPhotos::class, 'ct' => ShowContact::class];

    public function __construct(private ListingCardDataFactory $cards, private CardSender $sender) {}

    public function accepts(BotContext $ctx, CallbackPayload $payload): bool
    {
        $number = CallbackCodec::fromBase36($payload->args[0] ?? '');

        return $payload->action === 'cd' && $number !== null && $number > 0
            && count($payload->args) === 2 && isset(self::OPERATIONS[$payload->args[1]]);
    }

    public function handle(BotContext $ctx, CallbackPayload $payload): array
    {
        $lookup = $this->cards->for($ctx->user, (int) CallbackCodec::fromBase36($payload->args[0]), $ctx->locale);

        if ($lookup->isNotFound()) {
            return StaleCallbackHandler::replies($ctx->locale, removeKeyboard: false);
        }

        if (! $lookup->isFound()) {
            return [OpenListingByNumber::unavailable($ctx->locale)];
        }

        $card = $lookup->card;

        if ($card->withdrawn) {
            $this->sender->rerender($ctx, $card);

            return [new SilentAnswer];
        }

        return app(self::OPERATIONS[$payload->args[1]])->run($ctx, $card);
    }
}
