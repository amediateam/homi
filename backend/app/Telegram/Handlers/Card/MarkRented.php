<?php

namespace App\Telegram\Handlers\Card;

use App\Enums\Personal\ReportReason;
use App\Services\Delivery\CardSender;
use App\Services\Personal\HiddenService;
use App\Services\Personal\ListingResolver;
use App\Services\Personal\ReportQuota;
use App\Services\Personal\VoteService;
use App\Telegram\Analytics\BotEvents;
use App\Telegram\Rendering\BotText;
use App\Telegram\Rendering\ListingCardData;
use App\Telegram\Replies\SilentAnswer;
use App\Telegram\Replies\Toast;
use App\Telegram\Updates\BotContext;

/**
 * `Уже сдано` (`rt:1`) and `↩️ Не сдано` (`rt:0`) (WP-53, section 6; BOT-060, BTN-042, BTN-043), through the services
 * the Mini App's `POST` and `DELETE /listings/{number}/reports` use:
 *
 * - `rt:1` → `VoteService::report(…, Rented)`: one weighted vote per user and listing, the listing hidden for the voter
 *   inside the service; toast TXT-BOT-055; the pressed copy becomes the `Rented` variant;
 * - `rt:0` → `VoteService::withdraw(…, Rented)` under every number of the user's votes merged into the card's
 *   (`ListingResolver::numbersOf()`), then `HiddenService::unhide()` — the listing is shown again whatever hid it
 *   (section 6.3), so TXT-BOT-056 «Вернул объявление» is true; the `Default` variant.
 *
 * `rt:1` counts towards the daily report cap the Mini App's reports share (DEC-127, `ReportQuota`): past it the toast
 * `card.report_limit`, no vote, no redraw. A withdrawal is not counted. The write and the cap are decided once per
 * ledger row (`CardRowMemo`); a row older than the latest `rt` press of the user on the listing writes nothing and
 * answers silently (`CardRowMemo::superseded()`). Only the pressed copy is re-rendered (`CardSender::rerender()`).
 */
final readonly class MarkRented implements CardOperation
{
    public function __construct(
        private VoteService $votes,
        private HiddenService $hidden,
        private ListingResolver $resolver,
        private CardSender $sender,
        private ReportQuota $quota,
    ) {}

    public function run(BotContext $ctx, ListingCardData $card, string $op, ?string $value): array
    {
        $rented = $value === '1';

        $outcome = CardRowMemo::get($ctx);

        if ($outcome === null) {
            if (CardRowMemo::superseded($ctx, $card->number, 'rt')) {
                return [new SilentAnswer];
            }

            $outcome = match (true) {
                ! $rented => $this->withdraw($ctx, $card),
                $this->quota->refused($ctx->user) => 'limit',
                default => $this->report($ctx, $card),
            };
            CardRowMemo::put($ctx, $outcome);

            if ($outcome !== 'limit') {
                $card = $card->with(['rentedByViewer' => $rented]);
            }

            if ($outcome === 'changed') {
                app(BotEvents::class)->add($ctx->user, 'bot_card_action', ['op' => $rented ? 'rented' : 'rented_undo']);
            }
        }

        if ($outcome === 'limit') {
            return [new Toast(BotText::plain('card.report_limit', [], $ctx->locale))];
        }

        $this->sender->rerender($ctx, $card);

        return [new Toast(BotText::plain($rented ? 'card.rented.marked' : 'card.rented.undone', [], $ctx->locale))];
    }

    private function report(BotContext $ctx, ListingCardData $card): string
    {
        $this->quota->count($ctx->user);

        return $this->votes->report($ctx->user, $card->ref(), ReportReason::Rented)->changed ? 'changed' : 'unchanged';
    }

    private function withdraw(BotContext $ctx, ListingCardData $card): string
    {
        $user = $ctx->user;
        $pointer = $card->ref();
        $numbers = $this->resolver->numbersOf($card->number, $pointer, $user->listingVotes()->where('reason', ReportReason::Rented->value)->toBase());

        $withdrawn = $this->votes->withdraw($user, $pointer, ReportReason::Rented, $numbers);
        $unhidden = $this->hidden->unhide($user, $card->number);

        return $withdrawn || $unhidden ? 'changed' : 'unchanged';
    }
}
