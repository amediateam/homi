<?php

namespace App\Telegram\Handlers\Card;

use App\Services\Delivery\CardSender;
use App\Services\Personal\FavoriteService;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\ListingCardData;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;

/**
 * `⭐ В избранное` (`fv:1`) and `★ В избранном` (`fv:0`) (WP-53, section 5; BTN-039, BTN-040): the press sets the state
 * its label names through `FavoriteService` of WP-44 — never a toggle, so a stale copy does what it says or nothing
 * (LB-BOT-007) — then re-renders only the pressed copy (`CardSender::rerender()`) and answers TXT-BOT-048 or
 * TXT-BOT-049. It works in every variant and on a withdrawn listing too (`CardCallback` lets it through). The write
 * runs once per ledger row (`CardRowMemo`); a retry re-renders from the server state; a row older than the latest
 * `fv` press of the user on the listing writes nothing and answers silently (`CardRowMemo::superseded()`).
 */
final readonly class ToggleFavourite implements CardOperation
{
    public function __construct(private FavoriteService $favorites, private CardSender $sender) {}

    public function run(BotContext $ctx, ListingCardData $card, string $op, ?string $value): array
    {
        $on = $value === '1';

        if (CardRowMemo::get($ctx) === null) {
            if (CardRowMemo::superseded($ctx, $card->number, 'fv')) {
                return [new SilentAnswer];
            }

            $changed = $on ? $this->favorites->add($ctx->user, $card->ref()) : $this->favorites->remove($ctx->user, $card->number);
            CardRowMemo::put($ctx, $on ? 'on' : 'off');
            $card = $card->with(['favorite' => $on]);

            if ($changed) {
                app(BotEvents::class)->add($ctx->user, 'bot_card_action', ['op' => $on ? 'fav_on' : 'fav_off']);
            }
        }

        $this->sender->rerender($ctx, $card, keyboardOnly: true);

        return [new Toast(BotText::plain($on ? 'card.fav.added' : 'card.fav.removed', [], $ctx->locale))];
    }
}
